<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource;

class RemoteSearchConfigurationBodyFactory
{
    /**
     * Magento's storefront query suppresses stored fields because it only needs document IDs.
     * Remote LLM judgments also need approved product context from `_source`.
     *
     * @param array<string, mixed> $capturedBody
     * @return array<string, mixed>
     */
    public function create(array $capturedBody): array
    {
        $remoteBody = $capturedBody;

        if (($remoteBody['stored_fields'] ?? null) === '_none_') {
            unset($remoteBody['stored_fields']);
        }

        return $remoteBody;
    }
}
