# Installation, permissions, and recovery

This is an experimental extension for a disposable development store or a dedicated lab. Start with human judgments. LLM judgments are disabled by default and require a separately reviewed runtime and provider authorization.

## Compatibility

The package requires Mage-OS 3.4.x to 4.0.x and PHP 8.3, 8.4, or 8.5. Installed qualification uses Mage-OS 3.4.0 and 4.0.0, PHP 8.4, MySQL 8.4, and OpenSearch 3.8.0 with Search Relevance and ML Commons 3.8.0.0. Other Magento distributions and OpenSearch versions have not been qualified. Module unit checks across PHP versions do not establish full-store compatibility on every version.

The human workflow uses the pinned standard OpenSearch distribution. The optional LLM workflow has additional requirements and experimental limitations in [LLM operations](LLM-OPERATIONS.md). OpenSearch Hybrid is optional and remains a separate module.

## Install the package

Retain a database backup and the store's current `composer.json`, `composer.lock`, and deployment configuration. Record the exact module version or commit being evaluated.

For a published 1.0 release available through the store's configured Composer repositories, require the release constraint from the Mage-OS project root:

```bash
composer require 'mage-os/module-opensearch-relevance-workbench:^1.0'
```

The initial 1.0 release is currently [unreleased](../CHANGELOG.md). Until a tag and package source are published, use a reviewed checkout of the [Mage-OS Lab repository](https://github.com/mage-os-lab/module-opensearch-relevance-workbench). Record the exact commit before installation. Replace `/absolute/path/to/reviewed-workbench` below with that checkout. This is the source-review installation path:

```bash
composer config repositories.osrw path /absolute/path/to/reviewed-workbench
COMPOSER_MIRROR_PATH_REPOS=1 composer require mage-os/module-opensearch-relevance-workbench:@dev
```

After installing the package by either route:

```bash
bin/magento module:enable MageOS_OpenSearchRelevanceWorkbench
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:clean
bin/magento setup:db:status
bin/magento module:status MageOS_OpenSearchRelevanceWorkbench
```

Use the store's normal static-content deployment process when running in production mode. A mirrored path package copies the reviewed source into `vendor`; later source edits require reinstalling that package before testing them in the store.

The module uses the store's configured OpenSearch connection. Confirm that catalog search and `catalogsearch_fulltext` already work, then open **Marketing > OpenSearch Relevance Workbench** and run the read-only preflight. Use **Marketing > Search Performance** for [guided merchant reviews](MERCHANT-WORKFLOW.md), or follow [How it works](HOW-IT-WORKS.md) for advanced evaluation. Do not import the synthetic CI documents into a real catalog.

## Permissions and configuration

In **System > Permissions > User Roles**, grant the smallest required set under **OpenSearch Relevance Workbench**:

| Role | Permissions |
| --- | --- |
| Guided reviewer | Guided Merchant Search Reviews (No Live Changes or Paid AI) |
| Expert human evaluator | View Status and Results, Preview Query Data, Approve Query Snapshots, Curate Human Ratings, Manage Search Configurations, Run Offline Experiments |
| Evidence exporter | Export Evidence Packages in addition to evaluation access |
| Live operator | Activate and Roll Back Live Configuration in addition to review access |
| Settings operator | Manage Workbench Settings |
| Paid-judgment operator | Authorize Paid Judgments, separately granted after runtime and provider review |

Reviewers can compare results without either live-change or paid-work authority. Both guided and expert activation forms are tied to the live state shown when rendered; a stale or replayed form must be reloaded.

LLM settings are under **Stores > Configuration > Catalog > OpenSearch Relevance Workbench**. Keep them disabled for initial Lab review. Connector credentials stay in OpenSearch. The call and token figures are estimates based on declared settings; this extension does not enforce a provider spending cap or configure connector retries. Review the [LLM operations guide](LLM-OPERATIONS.md) before enabling them.

### Evaluation without live changes or paid judgments

For guided reviews, grant `MageOS_OpenSearchRelevanceWorkbench::merchant_review`. It permits the saved human workflow and creation of owned evaluation resources.

For advanced evaluation, grant these resources individually:

- `MageOS_OpenSearchRelevanceWorkbench::view`
- `MageOS_OpenSearchRelevanceWorkbench::preview_queries`
- `MageOS_OpenSearchRelevanceWorkbench::approve_snapshots`
- `MageOS_OpenSearchRelevanceWorkbench::curate_ratings`
- `MageOS_OpenSearchRelevanceWorkbench::manage_configurations`
- `MageOS_OpenSearchRelevanceWorkbench::run_experiments`

Add `MageOS_OpenSearchRelevanceWorkbench::export_proposals` for evidence export, `MageOS_OpenSearchRelevanceWorkbench::manage_settings` for schedules and configuration, and `MageOS_OpenSearchRelevanceWorkbench::cleanup_remote_resources` for ownership previews only when the role needs them.

Do not grant `MageOS_OpenSearchRelevanceWorkbench::apply_live_configuration` to a reviewer who must not change live search.

Do not grant `MageOS_OpenSearchRelevanceWorkbench::authorize_paid_judgments` to a reviewer who must not submit paid work.

Avoid unrestricted or parent-level grants that include those permissions. Verify the role using its own administrator account: evaluation should be available, with no apply, restore, or paid-submission action. The reviewer must not be able to edit roles to bypass the restriction.

## Upgrade and recovery

Run `setup:upgrade` after installing changed module code. The submission-safety data patch marks older unbound LLM authorizations as `SUBMISSION_UNKNOWN`, because the old record cannot prove whether OpenSearch accepted a request. It preserves the original authorization and prevents automatic resubmission. Use the existing run's **Refresh** action to recover a single matching remote identity. Missing, ambiguous, or mismatched records stay blocked and need operator investigation.

Do not downgrade to a version without the submission claim while uncertain runs remain unresolved. Disable new authorizations and retain the fixed code until those outcomes are accounted for.

New snapshot previews use privacy policy `osrw-privacy-v2`, which excludes email addresses embedded in phrases. Existing approved snapshots retain their original identities; review or replace them before disclosing query text externally.

## Disable and remove

Disabling is the reversible way to stop using the extension while keeping its records:

```bash
bin/magento module:disable MageOS_OpenSearchRelevanceWorkbench --clear-static-content
bin/magento setup:di:compile
bin/magento cache:clean
```

Verify that storefront search uses the stock query. Disabling preserves the recorded live activation; re-enabling can resume it. To retire an activation while the module remains enabled, use **Restore previous state**, inspect the result, and repeat only after reviewing the newly current state if earlier candidates exist.

For permanent package removal, first retain the database and Composer backups, record bound remote resources, and use the store's normal maintenance process:

```bash
bin/magento module:uninstall MageOS_OpenSearchRelevanceWorkbench --clear-static-content
bin/magento setup:di:compile
bin/magento cache:clean
```

The tested uninstall path omits `--remove-data`. It removes the Composer package while preserving Workbench database evidence and remote resources. Do not run a subsequent declarative-schema upgrade until you have reviewed its effect on the retained tables. OpenSearch resources, connectors, and credentials require a separate exact-identity cleanup decision. No module uninstall action deletes them.

To restore, reinstall the exact retained module version, enable it, run `setup:upgrade` and compilation, and verify the retained records and storefront state before opening the lab again.
