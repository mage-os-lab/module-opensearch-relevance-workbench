<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Judgment;

use MageOS\OpenSearchRelevanceWorkbench\Api\SearchRelevanceClientInterface;
use MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedBaselineConfiguration;
use MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\PersistedCandidateConfiguration;
use MageOS\OpenSearchRelevanceWorkbench\Model\Persistence\RemoteArtifactRepository;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\OwnedResourceNameFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\QuerySetContentIdentityFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\RemoteResource\RemoteSearchConfigurationBodyFactory;
use RuntimeException;
use UnexpectedValueException;

class LlmInputMaterializer
{
    public function __construct(
        private readonly RemoteArtifactRepository $remoteArtifactRepository,
        private readonly SearchRelevanceClientInterface $searchRelevanceClient,
        private readonly QuerySetContentIdentityFactory $querySetContentIdentityFactory,
        private readonly OwnedResourceNameFactory $ownedResourceNameFactory,
        private readonly RemoteSearchConfigurationBodyFactory $remoteBodyFactory,
        private readonly CanonicalJson $canonicalJson
    ) {
    }

    public function materialize(
        string $snapshotUuid,
        ApprovedQuerySnapshot $snapshot,
        PersistedBaselineConfiguration $baseline,
        PersistedCandidateConfiguration $candidate,
        int $actorId,
        string $requestedAt,
        string $correlationId
    ): MaterializedLlmInputs {
        $querySetId = $this->materializeQuerySet(
            $snapshotUuid,
            $snapshot,
            $actorId,
            $requestedAt,
            $correlationId
        );
        $baselineId = $this->materializeSearchConfiguration(
            $baseline->getConfigurationUuid(),
            'baseline',
            $baseline,
            $baseline->getTemplate()->getTemplate()['body'],
            $actorId,
            $requestedAt,
            $correlationId
        );
        $candidateId = $this->materializeSearchConfiguration(
            $candidate->getConfigurationUuid(),
            'candidate',
            $baseline,
            $candidate->getTemplate()->getTemplate()['body'],
            $actorId,
            $requestedAt,
            $correlationId
        );

        return new MaterializedLlmInputs($querySetId, [$baselineId, $candidateId]);
    }

    private function materializeQuerySet(
        string $snapshotUuid,
        ApprovedQuerySnapshot $snapshot,
        int $actorId,
        string $requestedAt,
        string $correlationId
    ): string {
        $remoteId = $this->remoteArtifactRepository->getQuerySetId($snapshotUuid);
        $payload = [
            'name' => $this->ownedResourceNameFactory->create('query-set', $snapshotUuid),
            'description' => 'Owned MageOS relevance workbench query snapshot',
            'sampling' => 'manual',
            'querySetQueries' => $snapshot->getRemoteQuerySetEntries(),
        ];

        if ($remoteId === null) {
            $response = $this->searchRelevanceClient->createQuerySet($payload);
            $remoteId = $this->extractUuid($response, 'query_set_id');
            $this->remoteArtifactRepository->bindQuerySetId(
                $snapshotUuid,
                $remoteId,
                $actorId,
                $requestedAt,
                $correlationId
            );
        }

        $source = $this->readSource($this->searchRelevanceClient->getQuerySet($remoteId), $remoteId);
        $remotePayload = [
            'description' => $source['description'] ?? null,
            'sampling' => $source['sampling'] ?? null,
            'querySetQueries' => $source['querySetQueries'] ?? null,
        ];

        if (
            ($source['name'] ?? null) !== $payload['name']
            || !hash_equals(
                $this->querySetContentIdentityFactory->hash($payload),
                $this->querySetContentIdentityFactory->hash($remotePayload)
            )
        ) {
            throw new RuntimeException('Bound remote query set no longer matches the approved snapshot');
        }

        return $remoteId;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function materializeSearchConfiguration(
        string $configurationUuid,
        string $kind,
        PersistedBaselineConfiguration $baseline,
        array $body,
        int $actorId,
        string $requestedAt,
        string $correlationId
    ): string {
        $remoteId = $this->remoteArtifactRepository->getSearchConfigurationId($configurationUuid);
        $payload = [
            'name' => $this->ownedResourceNameFactory->create($kind, $configurationUuid),
            'description' => 'Owned MageOS relevance workbench ' . $kind . ' configuration',
            'index' => $baseline->getPhysicalIndex(),
            'query' => $this->canonicalJson->encode($this->remoteBodyFactory->create($body)),
            'searchPipeline' => $baseline->getPipelineIdentity(),
        ];

        if ($remoteId === null) {
            $response = $this->searchRelevanceClient->createSearchConfiguration($payload);
            $remoteId = $this->extractUuid($response, 'search_configuration_id');
            $this->remoteArtifactRepository->bindSearchConfigurationId(
                $configurationUuid,
                $remoteId,
                $actorId,
                $requestedAt,
                $correlationId
            );
        }

        $source = $this->readSource(
            $this->searchRelevanceClient->getSearchConfiguration($remoteId),
            $remoteId
        );

        foreach (['name', 'index', 'query', 'searchPipeline'] as $field) {
            if (($source[$field] ?? null) !== $payload[$field]) {
                throw new RuntimeException('Bound remote search configuration no longer matches local evidence');
            }
        }

        return $remoteId;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractUuid(array $response, string $field): string
    {
        $value = $response[$field] ?? null;

        if (
            !is_string($value)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $value) !== 1
        ) {
            throw new UnexpectedValueException('Remote resource creation returned no UUID');
        }

        return strtolower($value);
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function readSource(array $response, string $resourceId): array
    {
        $hit = $response['hits']['hits'][0] ?? null;
        $source = is_array($hit) ? ($hit['_source'] ?? null) : null;

        if (!is_array($hit) || ($hit['_id'] ?? null) !== $resourceId || !is_array($source)) {
            throw new UnexpectedValueException('Remote resource response has no matching source');
        }

        return $source;
    }
}
