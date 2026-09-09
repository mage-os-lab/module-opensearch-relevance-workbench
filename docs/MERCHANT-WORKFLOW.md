# Guided merchant search reviews

The **Marketing > Search Performance** screen provides a saved, human-rated workflow. The existing advanced Workbench remains available under its own permissions.

1. Select a store view and 30 or 90 days of search history. Choose five eligible searches from a bounded list. The existing privacy filters and redirect exclusion apply.
2. Prepare a comparison that increases product-name weighting while preserving other active Workbench boosts. Rate the union of both versions' top ten results for each search. Save and continue, leave, and return through recent reviews. Unsaved changes produce a browser navigation warning.
3. Compare the results, review searches that scored worse first, and keep the current settings or explicitly apply an eligible change to that store view. The previous settings can be restored from the applied review.

The first proposal doubles the highest captured name boost, capped at the existing validated maximum of 20. It stops if name matching cannot be tuned or is already at the maximum. It does not tune Hybrid embeddings, generations, blend weights, or pipelines. This is a narrow sample of catalog search relevance, not evidence of higher sales or better results for all searches.

## Permissions and state

`MageOS_OpenSearchRelevanceWorkbench::merchant_review` permits the bounded guided review, including creation of owned evaluation resources on the configured OpenSearch service. It does not authorize paid AI or live changes. Applying and restoring additionally require `MageOS_OpenSearchRelevanceWorkbench::apply_live_configuration`.

Reviews are owned by an administrator and store view. Draft ratings live in `osrw_merchant_review`. Each POST validates the form key, ownership, store, revision, permitted stage, and live-change permission where applicable. A per-review lock prevents overlapping actions. Optimistic revisions reject stale tabs. GET requests never run experiments or change storefront settings.

Preparation checkpoints the approved snapshot, baseline, and candidate. Comparison checkpoints the immutable submitted judgment set. Failures preserve completed work and offer an explicit resume action. Product pairs and ranks must still match the frozen queue before submitting judgments. Existing index, coverage, judgment, known-item, improvement, and acceptance checks remain authoritative.

The baseline includes the Workbench boosts currently applied to search. Before comparison and applying, a fresh capture also checks for changes to the underlying mapped query. Applying and restoring compare the expected current activation inside the existing database transaction. A concurrent live change causes rejection. If the live event succeeds but saving review status fails, confirming the same action reconciles the saved status without repeating the live event.

Catalog product images supplement the frozen name and SKU where available. Missing images or catalog context do not imply availability or inventory status. No product ratings are inferred from images or populated automatically.

## Installing and checking

Follow [Installation and permissions](INSTALLATION.md), including `bin/magento setup:upgrade`, DI compilation when required by the deployment mode, static asset deployment, and cache refresh. Assign the guided-review permission to the intended roles. Expert permissions do not automatically grant the sibling guided permission unless the parent resource or all resources were granted.

Local checks:

```sh
composer test:unit
composer analyse
composer lint
```

Installed fixture check, after `dev/ci/assert-phase-one-baseline.php` seeds a disposable Mage-OS fixture:

```sh
php dev/ci/assert-merchant-review.php /path/to/disposable/mageos
```

This check creates saved synthetic reviews and owned remote evaluation artifacts, applies seeded accepted evidence only in the disposable fixture, and restores the previous local settings. It refuses a fixture without `var/.osrw-disposable-fixture`. Do not run it against a merchant store.

Local verification does not constitute production deployment or merchant usability acceptance. The proposal covers product-name weighting only; representative merchant usability qualification remains open.
