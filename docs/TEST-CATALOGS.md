# Test catalogs

The repository separates deterministic OpenSearch contract data from generated Magento products. Both use disposable environments. Neither supplies evidence of merchant usability, revenue lift, or production capacity.

## Deterministic contract fixture

The normal installed Mage-OS fixture starts with an empty Magento catalog. [assert-phase-one-baseline.php](../dev/ci/assert-phase-one-baseline.php) writes eight synthetic documents directly to its temporary OpenSearch index, using IDs `910001` through `910008`.

| Query intent | Relevant product | Distractor |
| --- | --- | --- |
| boots | Trail footwear | Boot decoration |
| red dress | Evening garment | Red dress poster |
| `MUG-001` | Ceramic mug | Other text matches |
| café table | Ceramic mug | Café table sign |
| winter coat | Insulated outerwear | Winter coat poster |

Synthetic query history includes an email-address exclusion case. The rating gate uses five eligible queries. The stale-product assertion deletes one document, so the completed contract fixture retains seven documents.

These documents bypass Magento product creation, EAV, websites, categories, stock, prices, visibility, and product indexing. They are appropriate for exact rankings, immutable identities, persistence, judgment coverage, acceptance, activation and rollback, stale evidence, and resource ownership checks. Never import them into a merchant catalog.

Run this lane using the [installed Mage-OS fixture](../dev/ci/README.md#installed-mage-os-fixture). The runner also exercises guided reviews, store isolation, uncertain LLM submission guards, and data-preserving lifecycle operations. Use the current runner output for test and resource counts.

## Generated Magento catalog

[prepare-large-catalog-profile.php](../dev/ci/prepare-large-catalog-profile.php) derives a catalog-only profile from Mage-OS 3.4.0's `setup/performance-toolkit/profiles/ce/small.xml`. It keeps product, configurable variation, category, attribute-set, image, website, store, source, and stock settings. It sets administrator, customer, order, coupon, cart-rule, and catalog-rule counts to zero and removes configuration overrides. The original profile remains unchanged.

The profile describes 800 standalone simple products, 16 configurable parents, and 24 variations per parent: 1,200 product entities and an expected 816 storefront-visible documents. Variations are not separate search results. These are generated products without representative human relevance labels.

[assert-large-catalog.php](../dev/ci/assert-large-catalog.php) requires at least 800 product entities and indexed documents, seeds 100 query-history rows from visible product SKUs, and checks snapshot, baseline, candidate, and rating-queue construction. It deliberately stops before activating a candidate.

### Runner limitation

The current [run-large-catalog.sh](../dev/ci/run-large-catalog.sh) calls the complete installed-system runner, whose final step uninstalls the module. Its later catalog assertion still needs Workbench services. The wrapper therefore needs its lifecycle order corrected before it can provide a complete catalog run. The individual generator and assertion require an installed module in a disposable store. Historical catalog results do not validate the current wrapper.

Do not run catalog generation against an existing merchant or development database. Use a new disposable store and retain its exact source identity, generated profile, and output when evaluating this lane.

## Representative relevance data

Meaningful ranking review requires representative products, approved search terms, and independent human judgments. Keep merchant datasets and completed review records outside this repository. Record dataset provenance, permitted use, privacy filtering, and retention in the private evidence store. Do not substitute generated labels for a human reference or treat synthetic NDCG improvements as merchant outcomes.
