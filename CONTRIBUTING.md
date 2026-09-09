# Contributing

This repository contains an experimental Mage-OS extension. Start with a reproducible [issue](https://github.com/mage-os-lab/module-opensearch-relevance-workbench/issues) or a small pull request against `main` in the [Mage-OS Lab repository](https://github.com/mage-os-lab/module-opensearch-relevance-workbench). Include the exact module commit, Mage-OS/PHP/OpenSearch versions, expected behavior, actual behavior, and the smallest synthetic fixture that reproduces the problem. Keep credentials, customer queries, and private operational paths out of issues and patches.

For local changes:

```bash
composer install
composer validate --strict --no-check-publish
composer test:unit
composer lint
composer analyse
```

Add a regression that fails before a bug fix and passes afterward. Use the disposable fixtures described in [dev/ci/README.md](dev/ci/README.md) for changes to persistence, module lifecycle, Magento integration, or OpenSearch contracts. Changes to Admin behavior also need an authenticated browser check. Paid-provider tests require separate authorization and are not part of ordinary CI.

Preserve the existing boundaries: immutable evidence identities, explicit human approval, separate live-change and paid-work permissions, exact owned remote IDs, bounded field boosts, and safe stock-query behavior. A patch must not silently expand query disclosure or allow background jobs to authorize paid work or activate search.

In the pull request, explain the problem, resulting behavior, verification commands and results, and any remaining limits. Describe schema/data changes and the upgrade and rollback behavior. A green unit suite alone does not establish production readiness.

The package includes OSL-3.0 and AFL-3.0 license texts. Do not add code, fixtures, images, or datasets without appropriate provenance and redistribution rights. Maintainers review contribution and licensing questions before accepting a change.

Report vulnerabilities through [SECURITY.md](SECURITY.md), rather than a public issue.
