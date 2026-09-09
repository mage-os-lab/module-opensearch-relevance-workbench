<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Judgment;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentResult;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentResultParser;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunStatePolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunPreview;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunEnvelope;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRunAuthorizationPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmRuntimeSettings;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmInputMaterializer;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\MaterializedLlmInputs;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceNameFactory;

use ReflectionClass;
use RuntimeException;

class LlmSubmissionSafetyTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';
    private const REMOTE = '22222222-2222-4222-8222-222222222222';

    public function testPollingDoesNotInvalidateCalibratedJudgment(): void
    {
        $repo = $this->createStub(LlmJudgmentRepository::class);
        $repo->method('get')->willReturn([
            'state' => 'CALIBRATED', 'remote_judgment_id' => self::REMOTE,
            'query_snapshot_uuid' => self::ID, 'processing_deadline_at' => '2026-09-09T10:30:00Z',
        ]);
        $client = $this->createStub(SearchRelevanceClientInterface::class);
        $client->method('getJudgment')->willReturn(['hits' => ['hits' => [['_id' => self::REMOTE, '_source' => ['status' => 'COMPLETED']]]]]);
        $parser = $this->createStub(LlmJudgmentResultParser::class);
        $parser->method('parse')->willReturn(new LlmJudgmentResult([
            ['query_hash' => str_repeat('a', 64), 'query_text' => 'boots', 'document_id' => '1', 'rating' => 1.0],
        ], []));
        $service = $this->service([
            LlmJudgmentRepository::class => $repo,
            SearchRelevanceClientInterface::class => $client,
            LlmJudgmentResultParser::class => $parser,
            LlmRunStatePolicy::class => new LlmRunStatePolicy(),
        ]);
        self::assertSame('CALIBRATED', $service->poll(self::ID, '2026-09-09T10:10:00Z', 'review-poll'));
    }

    public static function uncertainOutcomes(): iterable
    {
        yield 'lost response' => [false];
        yield 'local binding failed' => [true];
    }

    #[DataProvider('uncertainOutcomes')]
    public function testLostSubmissionResponseDoesNotCreateAnotherRemoteJob(bool $bindingFailed): void
    {
        $repo = $this->createStub(LlmJudgmentRepository::class);
        $repo->method('createAuthorized')->willReturn(self::ID);
        $state = 'AUTHORIZED';
        $repo->method('get')->willReturnCallback(static function () use (&$state): array {
            return ['state' => $state, 'remote_judgment_id' => null];
        });
        $repo->method('claimSubmission')->willReturnCallback(static function () use (&$state): bool {
            if ($state !== 'AUTHORIZED') {
                return false;
            }
            $state = 'SUBMISSION_UNKNOWN';
            return true;
        });
        if ($bindingFailed) {
            $repo->method('bindSubmitted')->willThrowException(new RuntimeException('Simulated local binding failure'));
        }
        $started = 0;
        $client = $this->createStub(SearchRelevanceClientInterface::class);
        $client->method('createJudgment')->willReturnCallback(static function () use (&$started, $bindingFailed): array {
            $started++;
            if ($started === 1 && !$bindingFailed) {
                throw new RuntimeException('Simulated lost response after remote acceptance');
            }
            return ['judgment_id' => self::REMOTE];
        });
        $materializer = $this->createStub(LlmInputMaterializer::class);
        $materializer->method('materialize')->willReturn(new MaterializedLlmInputs(self::ID, [self::ID, self::REMOTE]));
        $settings = $this->createStub(LlmRuntimeSettings::class);
        $settings->method('getProcessingTimeoutMinutes')->willReturn(15);
        $envelope = $this->createStub(LlmRunEnvelope::class);
        $envelope->method('getEnvelopeHash')->willReturn(str_repeat('a', 64));
        $envelope->method('getModelId')->willReturn('fixture-model');
        $envelope->method('getContextFields')->willReturn(['name']);
        $preview = new LlmRunPreview(self::ID, self::ID, self::REMOTE, self::ID, $envelope);
        $service = $this->service([
            LlmJudgmentRepository::class => $repo,
            SearchRelevanceClientInterface::class => $client,
            LlmInputMaterializer::class => $materializer,
            LlmRuntimeSettings::class => $settings,
            LlmRunAuthorizationPolicy::class => new LlmRunAuthorizationPolicy(),
            OwnedResourceNameFactory::class => new OwnedResourceNameFactory(),
        ]);
        try {
            $service->submit($preview, str_repeat('a', 64), 7, '2026-09-09T10:00:00Z', 'review-first');
            self::fail('Expected simulated response loss');
        } catch (RuntimeException $error) {
            self::assertSame(
                $bindingFailed ? 'Simulated local binding failure' : 'Simulated lost response after remote acceptance',
                $error->getPrevious()?->getMessage()
            );
        }
        try {
            $service->submit($preview, str_repeat('a', 64), 7, '2026-09-09T10:01:00Z', 'review-retry');
        } catch (RuntimeException) {
            // An uncertain run must stay blocked until its remote identity is recovered.
        }
        self::assertSame(1, $started, 'One frozen local run must not start two remote jobs after an uncertain response.');
    }

    private function service(array $overrides): LlmJudgmentService
    {
        $arguments = [];
        foreach ((new ReflectionClass(LlmJudgmentService::class))->getConstructor()->getParameters() as $parameter) {
            $type = $parameter->getType()->getName();
            $arguments[] = $overrides[$type] ?? $this->createStub($type);
        }
        return new LlmJudgmentService(...$arguments);
    }
}
