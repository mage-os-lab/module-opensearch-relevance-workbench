<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Merchant;

use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\NameWeightProposal;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedBaselineConfiguration;
use MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\BaselineTemplate;
use PHPUnit\Framework\TestCase;

class NameWeightProposalTest extends TestCase
{
    public function testRaisesCurrentNameWeightAndPreservesOtherLiveBoosts(): void
    {
        $baseline = $this->baseline(['multi_match' => ['fields' => ['name^3', 'description^4']]]);
        self::assertSame(['description' => 4.0, 'name' => 6.0], (new NameWeightProposal())->boosts($baseline, ['description' => 4.0, 'name' => 3.0]));
    }

    public function testStopsAtValidatedMaximum(): void
    {
        self::assertSame(['name' => 20.0], (new NameWeightProposal())->boosts(
            $this->baseline(['match' => ['name' => ['query' => '{{query}}', 'boost' => 15]]]), []
        ));
    }

    public function testAlreadyMaximumDoesNotOfferFakeChange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new NameWeightProposal())->boosts($this->baseline(['multi_match' => ['fields' => ['name^20']]]), []);
    }

    public function testMissingNameIsNotInvented(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new NameWeightProposal())->boosts($this->baseline(['multi_match' => ['fields' => ['description']]]), []);
    }

    private function baseline(array $query): PersistedBaselineConfiguration
    {
        return new PersistedBaselineConfiguration('baseline', 1, new BaselineTemplate(['body' => ['query' => $query]], [], 'hash'),
            ['name' => ['searchable' => true, 'sensitive' => false, 'dynamic' => false, 'type' => 'text']],
            'evidence', 'alias', 'physical', 'hash', '', 'hash');
    }
}
