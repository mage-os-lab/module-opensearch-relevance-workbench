<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Test\Unit\Model\RemoteResource;

use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\RemoteSearchConfigurationBodyFactory;
use PHPUnit\Framework\TestCase;

class RemoteSearchConfigurationBodyFactoryTest extends TestCase
{
    public function testRestoresSourceDocumentsForRemoteJudgmentContext(): void
    {
        $captured = [
            'query' => ['match' => ['name' => '{{queryText}}']],
            'stored_fields' => '_none_',
            'docvalue_fields' => ['_id', '_score'],
        ];

        $remote = (new RemoteSearchConfigurationBodyFactory())->create($captured);

        self::assertArrayNotHasKey('stored_fields', $remote);
        self::assertSame(['_id', '_score'], $remote['docvalue_fields']);
        self::assertArrayHasKey('stored_fields', $captured);
    }

    public function testPreservesAnExplicitStoredFieldSelection(): void
    {
        $captured = [
            'query' => ['match_all' => (object)[]],
            'stored_fields' => ['name'],
        ];

        self::assertSame(
            $captured,
            (new RemoteSearchConfigurationBodyFactory())->create($captured)
        );
    }
}
