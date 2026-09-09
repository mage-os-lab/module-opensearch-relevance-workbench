<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Merchant;

use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewService;
use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use PHPUnit\Framework\TestCase;

class ReviewServiceTest extends TestCase
{
    public function testReviewOnlyRoleCannotReachActivation(): void
    {
        [$service, $deps] = $this->service(['reviews', 'activation', 'experimentRepository']);
        $deps['reviews']->method('get')->willReturn($this->review('DECIDE'));
        $deps['activation']->expects(self::never())->method('activate');
        $deps['experimentRepository']->expects(self::never())->method('accept');
        $deps['reviews']->expects(self::never())->method('save');
        $this->expectExceptionMessage('Your role');
        $service->act('review', 7, 2, 'apply', ['confirm' => 'apply'], false, 1);
    }

    public function testWrongStoreCannotMutateOwnedReview(): void
    {
        [$service, $deps] = $this->service(['reviews']);
        $deps['reviews']->method('get')->willReturn($this->review('RATE'));
        $deps['reviews']->expects(self::never())->method('save');
        $this->expectExceptionMessage('different store');
        $service->act('review', 7, 2, 'keep', [], false, 2);
    }

    public function testStaleTabCannotChangeRevisionOrLiveState(): void
    {
        [$service, $deps] = $this->service(['reviews', 'activation']);
        $deps['reviews']->method('get')->willReturn($this->review('RATE'));
        $deps['reviews']->expects(self::never())->method('save');
        $deps['activation']->expects(self::never())->method('activate');
        $this->expectExceptionMessage('another tab');
        $service->act('review', 7, 1, 'keep', [], true, 1);
    }

    public function testSavePersistsDraftWithoutRunningAnExperiment(): void
    {
        [$service, $deps] = $this->service(['reviews', 'experiments']);
        $review = $this->review('RATE');
        $review['data']['queue'] = [['query_hash' => 'query', 'document_id' => '1']];
        $deps['reviews']->method('get')->willReturn($review);
        $deps['experiments']->expects(self::never())->method('run');
        $deps['reviews']->expects(self::once())->method('save')->willReturnCallback(static function ($r, $data) {
            self::assertSame([hash('sha256', "query\0" . '1') => 0.0], $data['ratings']);
            return array_replace($r, ['data' => $data]);
        });
        $result = $service->act('review', 7, 2, 'save', ['ratings' => [hash('sha256', "query\0" . '1') => '0']], false, 1);
        self::assertSame('RATE', $result['data']['stage']);
    }

    public function testKeepingSettingsDoesNotCallActivation(): void
    {
        [$service, $deps] = $this->service(['reviews', 'activation', 'live']);
        $review = $this->review('DECIDE');
        $deps['reviews']->method('get')->willReturn($review);
        $deps['reviews']->expects(self::once())->method('save')->willReturnCallback(static function ($r, $data) {
            self::assertSame('KEPT', $data['stage']);
            return array_replace($r, ['data' => $data]);
        });
        $deps['activation']->expects(self::never())->method('activate');
        $deps['live']->expects(self::never())->method('rollback');
        $service->act('review', 7, 2, 'keep', [], false, 1);
    }

    public function testReconcilesAppliedEventWithoutRepeatingLiveMutation(): void
    {
        [$service, $deps] = $this->service(['reviews', 'activation', 'experimentRepository']);
        $review = $this->review('DECIDE');
        $deps['reviews']->method('get')->willReturn($review);
        $deps['live']->method('getCurrent')->willReturn(new \MageOS\OpenSearchRelevanceWorkbench\Model\Activation\LiveActivation(
            'activation', 1, 'APPLY', 'candidate', 'experiment', null,
            ['type' => 'FIELD_BOOST', 'boosts' => ['name' => 2.0]], 'hash', 'index', 'alias', 7, '2026-09-05 12:00:00'
        ));
        $deps['activation']->expects(self::never())->method('activate');
        $deps['experimentRepository']->expects(self::never())->method('accept');
        $deps['reviews']->expects(self::once())->method('save')->willReturnCallback(static function ($r, $data) {
            self::assertSame('APPLIED', $data['stage']);
            self::assertSame('activation', $data['activation_uuid']);
            return array_replace($r, ['data' => $data]);
        });
        $service->act('review', 7, 2, 'apply', ['confirm' => 'apply'], true, 1);
    }

    public function testRestorePassesExactActivationToTransactionalGuard(): void
    {
        [$service, $deps] = $this->service(['reviews', 'live']);
        $review = $this->review('APPLIED');
        $review['data']['activation_uuid'] = 'activation';
        $deps['reviews']->method('get')->willReturn($review);
        $deps['live']->method('getCurrent')->willReturn(null);
        $deps['live']->expects(self::once())->method('rollback')
            ->with(1, 7, self::anything(), self::anything(), 'activation')->willReturn('restored');
        $deps['reviews']->expects(self::once())->method('save')->willReturnCallback(static function ($r, $data) {
            self::assertSame('RESTORED', $data['stage']);
            return array_replace($r, ['data' => $data]);
        });
        $service->act('review', 7, 2, 'restore', ['confirm' => 'restore'], true, 1);
    }

    private function service(array $mockNames): array
    {
        $dependencies = [];
        foreach ((new \ReflectionClass(ReviewService::class))->getConstructor()->getParameters() as $parameter) {
            $dependencies[$parameter->getName()] = $parameter->getName() === 'policy'
                ? new ReviewPolicy(new CanonicalJson()) : (in_array($parameter->getName(), [...$mockNames, 'locks'], true)
                    ? $this->createMock($parameter->getType()->getName()) : $this->createStub($parameter->getType()->getName()));
        }
        $dependencies['locks']->method('lock')->willReturn(true);
        $dependencies['locks']->expects(self::once())->method('unlock');
        return [new ReviewService(...array_values($dependencies)), $dependencies];
    }

    private function review(string $stage): array
    {
        return ['id' => 'review', 'actor_id' => 7, 'store_id' => 1, 'revision' => 2,
            'data' => ['stage' => $stage, 'ratings' => [], 'current_activation' => 'stock', 'experiment_uuid' => 'experiment']];
    }
}
