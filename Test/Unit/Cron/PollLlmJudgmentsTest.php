<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Cron;

use MageOS\OpenSearchRelevanceWorkbench\Cron\PollLlmJudgments;
use MageOS\OpenSearchRelevanceWorkbench\Model\Judgment\LlmJudgmentService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\LlmJudgmentRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PollLlmJudgmentsTest extends TestCase
{
    public function testPollsOnlyRunsWithRemoteIdentities(): void
    {
        $repository = $this->createMock(LlmJudgmentRepository::class);
        $service = $this->createMock(LlmJudgmentService::class);
        $logger = $this->createMock(LoggerInterface::class);
        $repository->expects(self::once())->method('listPending')->willReturn([
            [
                'judgment_uuid' => '11111111-1111-4111-8111-111111111111',
                'remote_judgment_id' => null,
            ],
            [
                'judgment_uuid' => '22222222-2222-4222-8222-222222222222',
                'remote_judgment_id' => '33333333-3333-4333-8333-333333333333',
            ],
        ]);
        $service->expects(self::once())
            ->method('poll')
            ->with(
                '22222222-2222-4222-8222-222222222222',
                self::callback(static fn (string $observedAt): bool => $observedAt !== ''),
                self::callback(static fn (string $correlationId): bool => strlen($correlationId) === 32)
            );
        $logger->expects(self::never())->method('error');

        (new PollLlmJudgments($repository, $service, $logger))->execute();
    }
}
