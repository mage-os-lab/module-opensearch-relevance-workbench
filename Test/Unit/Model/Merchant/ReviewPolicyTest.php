<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\Merchant;

use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewPolicy;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\QuerySnapshotPreview;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\QuerySnapshotEntry;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\SnapshotPolicy;
use PHPUnit\Framework\TestCase;

class ReviewPolicyTest extends TestCase
{
    public function testSelectionFreezesExactlyFiveAndRebindsHash(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $pool = $this->pool();
        $selection = array_map(static fn ($entry) => $entry->getQueryHash(), array_slice($pool->getEntries(), 1));
        $selected = $policy->select($pool, array_reverse($selection));
        self::assertCount(5, $selected->getEntries());
        self::assertNotSame($pool->getSnapshotHash(), $selected->getSnapshotHash());
        self::assertSame($selected->getSnapshotHash(), $policy->select($pool, $selection)->getSnapshotHash());
        self::assertSame(1, $selected->getExcludedCounts()['NOT_SELECTED_FOR_REVIEW']);
        self::assertSame(1, $selected->approve($selected->getSnapshotHash(), 7, '2026-09-05T12:00:00Z')->getStoreId());
    }

    public function testUnlistedSearchCannotEnterApprovedSnapshot(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $this->expectException(\InvalidArgumentException::class);
        $policy->select($this->pool(), ['fake', 'b', 'c', 'd', 'e']);
    }

    public function testDuplicatesCannotReduceReviewCoverage(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $this->expectException(\InvalidArgumentException::class);
        $policy->select($this->pool(), array_fill(0, 5, hash('sha256', 'term0')));
    }

    public function testDraftRatingsResumeWithoutTreatingZeroAsMissing(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $queue = [['query_hash' => 'q', 'document_id' => '1'], ['query_hash' => 'q', 'document_id' => '2']];
        $one = $policy->pairKey('q', '1');
        $two = $policy->pairKey('q', '2');
        $draft = $policy->ratings($queue, [], [$one => '0']);
        self::assertSame([$one => 0.0], $draft);
        self::assertSame([$one => 0.0, $two => 0.5], $policy->ratings($queue, $draft, [$two => '0.5'], true));
    }

    public function testIncompleteRatingsCannotBeSubmitted(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $this->expectException(\InvalidArgumentException::class);
        $policy->ratings([['query_hash' => 'q', 'document_id' => '1']], [], [], true);
    }

    public function testForgedProductCannotBeRated(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $this->expectException(\InvalidArgumentException::class);
        $policy->ratings([['query_hash' => 'q', 'document_id' => '1']], [], [$policy->pairKey('q', '2') => '1']);
    }

    public function testRatingsCannotUseArbitraryNumericScale(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $this->expectException(\InvalidArgumentException::class);
        $policy->ratings([['query_hash' => 'q', 'document_id' => '1']], [], [$policy->pairKey('q', '1') => '0.8']);
    }

    public function testClosedReviewCannotBeApplied(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ReviewPolicy(new CanonicalJson()))->assertStage(['stage' => 'KEPT'], 'DECIDE');
    }

    public function testPersistedKeyOrderDoesNotInvalidateFrozenQueue(): void
    {
        $policy = new ReviewPolicy(new CanonicalJson());
        $saved = [['document_id' => '1', 'query_hash' => 'q', 'baseline_rank' => 1]];
        self::assertTrue($policy->queueMatches($saved, [['query_hash' => 'q', 'baseline_rank' => 1, 'document_id' => '1']]));
        self::assertFalse($policy->queueMatches($saved, [['query_hash' => 'q', 'baseline_rank' => 2, 'document_id' => '1']]));
    }

    private function pool(): QuerySnapshotPreview
    {
        $entries = [];
        for ($i = 0; $i < 6; $i++) {
            $entries[] = new QuerySnapshotEntry($i + 1, 'term' . $i, hash('sha256', 'term' . $i), 10, 5, '2026-09-05 12:00:00');
        }
        return new QuerySnapshotPreview(1, 6, $entries, [], new SnapshotPolicy(1, 15, 5, 20, false, 120, 'v1'),
            ['updated_at' => '2026-09-05 12:00:00', 'query_id' => 6], str_repeat('a', 64));
    }
}
