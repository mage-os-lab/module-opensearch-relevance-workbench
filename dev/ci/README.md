# Development and CI fixtures

Run commands from the repository root. Fixtures create temporary databases, search documents, users, and evaluation resources. Use their dedicated containers and a new disposable installation path for every run. Fixed fixture credentials are for local tests and CI only.

## Source checks

```bash
composer install
composer validate --strict --no-check-publish
composer test:unit
composer lint
composer analyse
```

[CI](../../.github/workflows/ci.yml) runs source checks on PHP 8.3, 8.4, and 8.5, OpenSearch contract/security checks, and an installed Mage-OS 3.4.0 fixture on PHP 8.4. Optional LLM catalogs are excluded from ordinary CI.

## OpenSearch contracts

```bash
composer fixture:up
composer test:integration
composer fixture:down

composer fixture:security:up
composer test:security
composer fixture:security:down
```

The standard distribution is pinned by digest in [docker-compose.integration.yml](../../docker-compose.integration.yml). Contracts cover owned query sets, search configurations, human judgments, experiments, validation, identity checks, and cleanup.

## OpenSearch permissions

[SearchRelevancePermissionsTest](../../Test/SecurityIntegration/OpenSearch/SearchRelevancePermissionsTest.php) is the executable reference for the tested Search Relevance cluster actions and the four index-evidence actions: `indices:admin/aliases/get`, `indices:admin/mappings/get`, `indices:monitor/settings/get`, and `indices:monitor/stats`. [LlmJudgmentPermissionsTest](../../Test/SecurityIntegration/OpenSearch/LlmJudgmentPermissionsTest.php) isolates the permissions used by the LLM contract.

Both restricted fixture roles deny direct catalog-document searches and cluster-settings reads. They test the API boundary separately from the full Magento application. The application also performs catalog searches, capability checks, and uncertain-judgment recovery searches through the store's configured OpenSearch client. Account for those operations when configuring an application role; do not copy the isolated fixture role as a complete store role.

## Installed Mage-OS fixture

The public lane installs Mage-OS 3.4.0 and 4.0.0 with PHP 8.4, MySQL 8.4, and pinned OpenSearch 3.8.0. It has no private Composer dependency. Locally, `MAGEOS_VERSION` selects the exact Mage-OS version to install (default 3.4.0).

```bash
composer fixture:mageos:up
MAGEOS_FIXTURE_ROOT=/private/tmp/osrw-mageos-contract \
MAGEOS_PHP_BINARY=/opt/homebrew/opt/php@8.4/bin/php \
dev/ci/run.sh
composer fixture:mageos:down
```

Use the PHP 8.4 binary path for your machine. The runner refuses to overwrite an existing fixture directory. It compiles dependency injection, checks schema status, reindexes catalog search, and runs:

- Storefront and GraphQL baseline capture with two sentinels and five validation queries per surface.
- Snapshot privacy filtering and approval, field-boost candidates, immutable human ratings, experiments, evidence acceptance, export, and exact reuse.
- Rejection of partial search responses before evidence can be accepted.
- Activation, query application, duplicate/stale action rejection, audit history, and rollback to stock.
- Guided review persistence, ownership, revisions, separate live permission, and restoration.
- Database submission claims, atomic remote binding, polling/calibration concurrency, and legacy authorization quarantine without provider calls.
- Product movement, stale and deleted-product evidence, curated metadata, local draft scheduling, and ownership-only cleanup preview.
- Store-context isolation, module disable/re-enable, schema upgrade, and data-preserving Composer uninstall.

The lifecycle checks inventory all thirteen Workbench tables and the actual bound remote resources. They compare retained state and exact resource identities instead of assuming a fixed remote-resource count.

The runner ends with the module uninstalled while retaining its database and OpenSearch evidence. The uninstall rehearsal requires the disposable marker and unauthenticated loopback OpenSearch; it omits `--remove-data`. Use a separately installed disposable store for browser review. See [Installation](../../docs/INSTALLATION.md).

## Optional LLM runtime

The custom image remains experimental. Read [LLM operations](../../docs/LLM-OPERATIONS.md) before using it. The following commands use a deterministic local stub and require no paid provider.

```bash
composer fixture:llm:up
OSRW_ENABLE_LLM_CACHE_PROBE=1 \
OSRW_LLM_OPENSEARCH_URL=http://127.0.0.1:9217 \
OSRW_OPENAI_STUB_URL=http://127.0.0.1:9318 \
./vendor/bin/phpunit --configuration phpunit.integration.xml.dist \
Test/Integration/OpenSearch/LlmJudgmentRuntimeContractTest.php
composer fixture:down
```

The runtime suite covers successful, partial, malformed, failed, retry-exhausted, and timed-out judgments plus cache behavior. The separately opt-in restart probe is defined in that test file; it interrupts only a dedicated disposable container. None of these checks establishes real-provider calibration or billing limits.

For the restricted LLM role:

```bash
docker compose -f docker-compose.security.yml -f docker-compose.security.llm.yml up -d --wait
OSRW_ENABLE_LLM_SECURITY_PROBE=1 \
OSRW_SECURITY_URL=https://127.0.0.1:9228 \
./vendor/bin/phpunit --configuration phpunit.security.xml.dist
docker compose -f docker-compose.security.yml -f docker-compose.security.llm.yml down -v --remove-orphans
```

For installed-system regression against the reviewed custom image:

```bash
docker build --no-cache --provenance=false --build-arg SOURCE_DATE_EPOCH=0 \
  --file Test/Fixture/OpenSearch/Dockerfile.llm \
  --tag osrw-mageos-llm-runtime-candidate:3.8.0.0 .
dev/ci/assert-llm-runtime-image.sh
docker compose -f dev/ci/compose.yaml -f dev/ci/compose.llm-runtime.yaml up -d --wait --no-build
MAGEOS_FIXTURE_ROOT=/private/tmp/osrw-mageos-llm-runtime \
MAGEOS_PHP_BINARY=/opt/homebrew/opt/php@8.4/bin/php \
dev/ci/run.sh
docker compose -f dev/ci/compose.yaml -f dev/ci/compose.llm-runtime.yaml down -v --remove-orphans
```

[assert-llm-runtime-image.sh](assert-llm-runtime-image.sh) pins the retained local image ID `sha256:f07870c3cdd004c542249921f7c092b8c092f5f42549a7faf9190b5ea14b3781` and its JAR and license hashes. An image built on another architecture may differ and requires separate qualification. The check rejects mutable-tag drift before Compose starts. The installed lane tests construction and human-workflow regression; it does not submit paid LLM work.

[preview-llm-runtime-retirement.sh](preview-llm-runtime-retirement.sh) requires `OSRW_RUNTIME_RETIREMENT_OWNER`, checks the same image, and inventories local dependent containers. It performs no deletion. `LOCAL_PRECHECK_PASS` covers local dependencies only; other hosts, retention, and any actual removal need their own review.

## Private qualification records

Keep completed evidence records outside the repository. The six generic examples below contain no credentials and retain their existing filenames for compatibility with the validators.

| Record | Example | Validator |
| --- | --- | --- |
| Preregistration | [phase-2-preregistration.example.json](../../docs/acceptance/phase-2-preregistration.example.json) | [validate-phase-two-preregistration.php](validate-phase-two-preregistration.php) |
| Authorization | [phase-2-authorization.example.json](../../docs/acceptance/phase-2-authorization.example.json) | [validate-phase-two-authorization.php](validate-phase-two-authorization.php) |
| Provider result and calibration | [phase-2-result.example.json](../../docs/acceptance/phase-2-result.example.json) | [validate-phase-two-result.php](validate-phase-two-result.php) |
| Operations | [phase-2-operations.example.json](../../docs/acceptance/phase-2-operations.example.json) | [validate-phase-two-operations.php](validate-phase-two-operations.php) |
| Deterministic failure states | [phase-2-failure.example.json](../../docs/acceptance/phase-2-failure.example.json) | [validate-phase-two-failure.php](validate-phase-two-failure.php) |
| Complete manifest | [phase-2-manifest.example.json](../../docs/acceptance/phase-2-manifest.example.json) | [validate-phase-two-manifest.php](validate-phase-two-manifest.php) |

Each validator takes the records in table order through its own row. For the complete packet:

```bash
php dev/ci/validate-phase-two-manifest.php \
  /private/session/path/phase-2-preregistration.json \
  /private/session/path/phase-2-authorization.json \
  /private/session/path/phase-2-result.json \
  /private/session/path/phase-2-operations.json \
  /private/session/path/phase-2-failure.json \
  /private/session/path/phase-2-manifest.json
```

Validators return canonical hashes and reason codes without echoing the records. They check identity, chronology, owners, disclosure, calibration, usage, and preservation evidence. A passing packet remains `REVIEW_CANDIDATE` with its external gates open. It proves internal consistency only and never authorizes provider work, deployment, interruption, activation, or deletion. Generic `OPEN` examples intentionally fail until completed with valid evidence.

## Catalog fixtures

See [Test catalogs](../../docs/TEST-CATALOGS.md) for the eight-document contract fixture, generated Magento product profile, and the current lifecycle-order limitation in the optional large-catalog wrapper.

## Licensed Hyvä qualification

Composer authentication must already exist in the operator's credential store. Supply an HTTPS repository URL without embedded credentials and an exact licensed version:

```bash
OSRW_HYVA_REPOSITORY_URL=https://licensed-repository.example/ \
OSRW_HYVA_VERSION=1.5.2 \
MAGEOS_FIXTURE_ROOT=/private/tmp/osrw-mageos-hyva \
MAGEOS_PHP_BINARY=/opt/homebrew/opt/php@8.4/bin/php \
dev/ci/run.sh
```

Start the standard fixture services first and stop them afterward. This opt-in lane activates `Hyva/default` and runs the same storefront and GraphQL capture checks. The standard CI lane remains free of private dependencies.
