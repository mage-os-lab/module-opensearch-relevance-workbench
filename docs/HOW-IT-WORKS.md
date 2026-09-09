# How the OpenSearch Relevance Workbench extension works

## Purpose and boundary

OpenSearch Relevance Workbench gives a Mage-OS administrator a controlled way to compare the stock catalog-search query with a narrowly modified candidate, judge exact results, and decide whether that candidate should serve storefront search.

The module can create human or bounded LLM judgments, activate one supported field-boost candidate, and restore the immediately preceding live state. It is experimental and not production qualified. Optional LLM judgments are disabled by default; their runtime requirements and limitations are documented in [LLM operations](LLM-OPERATIONS.md). The module does not accept arbitrary query DSL, store connector credentials, change index aliases, or expose remote deletion. Human review remains the calibration and override authority.

The advanced Admin page is under **Marketing > OpenSearch Relevance Workbench**. The [guided merchant workflow](MERCHANT-WORKFLOW.md) is under **Marketing > Search Performance** and saves the operator's selected searches, draft ratings, and progress. Guided comparisons capture the Workbench boosts currently applied to the selected store; advanced baseline capture starts from the unmodified native query.

The module uses Mage-OS's configured OpenSearch client, so it does not introduce another OpenSearch credential store.

## Workflow at a glance

The Admin surface presents six steps and keeps one primary step visible at a time:

1. **Readiness:** run preflight and inspect runtime or regression blockers.
2. **Snapshot:** preview recent Magento search terms and approve an exact immutable query snapshot.
3. **Tune:** capture the stock Mage-OS query and create one candidate by changing approved field boosts.
4. **Judge:** create a five-query human judgment, prepare a 20-query calibration set, or preview and separately authorize a bounded LLM judgment.
5. **Compare:** run the offline experiment, inspect NDCG@10, coverage, regressions, and index freshness, then explicitly accept qualifying evidence.
6. **Activate:** recheck exact index evidence, apply the accepted candidate, or restore the prior live state.

An accepted winner can also be downloaded as a content-addressed evidence package. That JSON is evidence, not an import format.

Each durable step stores immutable identities and an append-only audit event. If an upstream identity changes, downstream work is rejected or classified as stale instead of silently being reused.

Store-scoped artifact selectors and history tables label each store view by both its current name and stable numeric ID, for example `Outlet (#2)`. Candidate and snapshot UUIDs remain visible. If a historical store view has been removed, the interface falls back to `Store #<id>` rather than hiding or mislabeling its audit history.

The **Catalog focus** control narrows the Admin workspace to one active store view. The choice is stored in the authenticated administrator's session, survives POST redirects, filters store-scoped workflow progress and history before they are rendered, and preselects that store for new snapshots and schedules. **All store views** restores the combined audit view. Changing this focus does not change Magento search configuration, activate a candidate, or alter another administrator's session.

## 1. Preflight

Preflight reads the selected Mage-OS search engine, configured cluster version, installed OpenSearch plugins, and Search Relevance Workbench statistics. It supports stock OpenSearch and Mage-OS OpenSearch Hybrid. It reports whether the human workflow is ready, identifies the evaluation scope, and includes reason codes when a capability is missing.

With OpenSearch Hybrid selected, the Workbench targets the contract-defined native top-100 candidate and score stage. This is the merchant-controlled lexical input used by Hybrid fusion. Candidate construction and Search Relevance experiments do not change the active Hybrid generation, encoder, embeddings, dense query, fusion weights, result pipeline, or availability ordering. The Workbench labels this scope `HYBRID_NATIVE_CANDIDATE`; it does not present native-stage evidence as an end-to-end Hybrid ranking comparison.

Human readiness requires the configured search engine and Search Relevance query-set, configuration, judgment, and experiment capabilities. LLM readiness additionally requires the cluster capability, an explicit private-lab enable flag, and at least one allowlisted deployed model. A ready response is labeled `LLM_RUNTIME_REVIEWED_LAB_ONLY`; it is not a production qualification claim.

Magento stores deployed model IDs, display names, provider labels, the frozen prompt, disclosed-field allowlist, and numeric limits. It has no connector endpoint, key, token, or secret field. The prompt must include one result placeholder, `{{hits}}` or `{{results}}`, and one query placeholder, `{{queryText}}` or `{{searchText}}`, matching the OpenSearch Search Relevance LLM judgment contract.

## 2. Query snapshot preview and approval

The source is Magento's `search_query` table for one active customer store view and an exact date window. The preview policy controls:

- minimum popularity
- positive-result query limit
- zero-result query limit
- total query limit
- whether redirects are eligible

Source reads are ordered by `updated_at` and `query_id` and bounded to 100,000 rows. Preview then:

1. keeps active rows for the selected store;
2. rejects terms below the popularity floor;
3. rejects redirects unless explicitly included;
4. rejects terms matching the privacy policy, including email addresses;
5. normalizes accepted text to Unicode NFC;
6. sorts positive-result and zero-result strata deterministically;
7. applies the stratum and total limits;
8. records the source high-water boundary;
9. hashes the selected entries, policy, metadata, and boundary as canonical JSON.

The preview shows exclusions before anything is approved. Approval must submit the exact preview SHA-256. A different hash fails. Saving the same approved content again returns the existing local snapshot rather than creating another identity.

Optional category and brand metadata is accepted only for queries present in that exact preview. The stored values are marked `MERCHANT_CURATED`, become part of the immutable snapshot hash, and are flattened into remote query-set custom fields only after approval.

Scheduled collection uses the same preview logic, but it saves a local `DRAFT`. Cron cannot approve the draft.

## 3. Native OpenSearch baseline capture

The baseline is captured from Mage-OS itself rather than reconstructed from assumptions about Magento search.

For the storefront path, the module starts frontend store emulation and executes the `quick_search_container` collection twice with two different collision-resistant sentinel terms. A late mapper plugin records the unchanged Mage-OS native OpenSearch request for baseline capture before applying any currently active Workbench transformation to the real storefront request. This keeps each comparison anchored to the unmodified native query even when another candidate is live.

Under the Hybrid engine, its adapter obtains the native top-100 candidate universe through the same Mage-OS OpenSearch mapper. The Workbench captures and evaluates that native request, and an activated field boost changes only that lexical input before Hybrid reranking. The dense and pipeline portions remain owned by the Hybrid extension.

Hybrid's candidate route maps a 100-result request while its known-item fallback maps the storefront's requested result window. Before compiling and validating the baseline template, the Workbench normalizes both captured paging windows to its existing bounded 12-result evaluation size. This removes route-only paging variance while preserving the mapped query, fields, filters, aggregations, and index evidence used for the comparison.

The template compiler compares the two requests recursively. Only locations that changed from sentinel one to sentinel two may become the reserved `{{queryText}}` variable. Any other difference, missing sentinel, reserved-token collision, or partial collision fails capture and reports the exact JSON pointer path.

The captured template is then rendered and executed for the first five approved snapshot queries. The validation evidence stores query hashes, request hashes, and result counts, not raw query text.

Baseline evidence also freezes:

- the target alias emitted by Mage-OS;
- the one physical index behind that alias;
- the OpenSearch index UUID;
- mapping and settings hashes;
- primary-shard boundaries;
- document count;
- mapped field capabilities;
- the exact request template and its hash.

The GraphQL mapper can be qualified through the separate GraphQL capture harness. Storefront and GraphQL requests have separate template identities because their structures are not assumed to be interchangeable.

## 4. Candidate construction

The module supports one candidate transformation: a bounded field boost.

The administrator selects fields from the captured mapping registry. A field is eligible only when it is:

- present in the approved registry;
- searchable;
- non-sensitive;
- non-dynamic;
- mapped as `text` or `keyword`;
- actually present in the captured query template.

Each boost must be between `0.1` and `20.0`. The compiler changes only recognized query field lists and `match`, `match_phrase`, or `match_phrase_prefix` field clauses. It cannot introduce a new query structure, index, pipeline, script, or arbitrary JSON fragment.

The candidate is rendered and executed against the baseline's frozen physical index for the same first five approved queries. It is persisted only after all five validation searches complete. Timed-out, failed-shard, prematurely terminated, or missing completion status is rejected. Requests disable partial search results so incomplete retrieval cannot become evaluation evidence.

## 5. Human rating queue

The queue rechecks that the current alias, physical index, mapping, settings, shards, and document count still match the baseline evidence. A changed index blocks rating and requires a fresh baseline.

For a normal human run, the module executes the first five approved queries against baseline and candidate templates to a depth of ten. A calibration run uses 20 queries. Both build the de-duplicated union of result lists and show each product's name, SKU, baseline rank, and candidate rank.

The Tune history remains an audit view and can show candidates bound to older catalog indexes. Judge selectors use a narrower runnable-candidate list. A candidate appears there only when it is locally `VALID`, its parent baseline exists for the same store, and a fresh capture still matches the baseline's physical index and complete index-evidence hash. If OpenSearch is unavailable, the affected alias has no runnable candidate rather than exposing an action that will fail after submission.

The reviewer assigns one of three relevance grades:

- `0`: not relevant
- `0.5`: partially relevant
- `1`: relevant

The immutable judgment set binds every rating to the query hash, document ID, reviewer, rating time, query snapshot, and index evidence. Partial forms and changed identities are rejected.

## 5A. LLM judgment and calibration

The LLM action is a two-step boundary. Preview is read-only. It executes bounded baseline and candidate searches locally, freezes the product context to approved `name` and optional `sku` fields, and displays the exact model, provider, prompt, query count, depth, token limit, declared retry limit, estimated maximum calls, optional estimated spend, cache identity, and envelope SHA-256.

Submission is a separate POST action protected by `authorize_paid_judgments`. The administrator must confirm the exact preview hash within five minutes. A changed snapshot, configuration, index identity, model, prompt, disclosure, or numeric limit requires a new preview and authorization. Calls already accepted by OpenSearch cannot be reliably cancelled. The displayed call, token, and spend figures do not enforce provider spending limits or configure connector retries; see [LLM operations](LLM-OPERATIONS.md#cost-estimates-and-enforcement).

OpenSearch owns connector credentials and provider transport. The module materializes the exact query set and two search configurations, submits the bounded LLM judgment, and stores the remote identity plus explicit state. Magento's captured storefront request disables stored fields because the storefront only needs product IDs. Remote materialization removes only that `_none_` suppression so OpenSearch can assemble the explicitly approved product context; the connector still receives only the fields frozen in the authorization envelope. Before paid creation, the module commits one submission claim and disables transport retries. A lost response or persistence failure leaves the run `SUBMISSION_UNKNOWN` and blocks another attempt. **Refresh** performs read-only recovery and binds a remote identity only when one complete result matches the frozen authorization. Missing, ambiguous, or mismatched results stay blocked.

Cron polls bound processing runs every five minutes but cannot submit or authorize work. Uncertain submissions need an explicit Refresh action. Terminal calibration states and conditional database writes prevent a late poll from overwriting newer results.

Run states are intentionally conservative:

- `SUBMISSION_UNKNOWN` while the original submission outcome is unresolved;
- `REMOTE_PROCESSING` before the deadline;
- `INTERRUPTED` when a still-processing upstream run crosses its deadline;
- `FAILED` for a terminal failure or a completed remote payload that violates the frozen rating contract;
- `PARTIAL` when any expected item is failed or unrated, or when a terminal response contains no ratings;
- `AWAITING_CALIBRATION` only for a complete result;
- `EXPLORATORY` after calibration runs but the query, pair, agreement, or known-item gate does not pass;
- `CALIBRATED` only after the human gate passes.

Search Relevance 3.8 does not resume an in-memory judgment after OpenSearch restarts. The module does not invent a result or automatically resubmit. Another run requires a new exact authorization.

Calibration requires a separate human judgment on the same frozen snapshot and index evidence. The registered gate requires at least 20 queries, at least 100 query-document pairs, quadratic weighted kappa of at least 0.60, and no gross failure on a declared known-item query. Disagreements remain visible.

Human ratings become overrides for exact query-document pairs. The effective immutable judgment is the union of LLM ratings and human overrides, with the human value taking precedence. Only this calibrated effective judgment is decision eligible.

## 6. Experiment execution

An experiment requires one compatible approved snapshot, baseline, candidate, and judgment set. The judgment can be human or a calibrated effective LLM set. Compatibility checks require the same store and frozen index identity. An uncalibrated LLM set is rejected before experiment execution.

The module materializes owned OpenSearch Search Relevance Workbench resources with deterministic names and exact local-to-remote bindings:

- one query set;
- one baseline search configuration;
- one candidate search configuration;
- one imported pointwise human judgment;
- one pairwise experiment;
- one pointwise baseline experiment;
- one pointwise candidate experiment.

Before reusing an existing remote resource, the module reads it back and compares its name and content identity with the local immutable artifact. A mismatch fails closed. Repeating an experiment with the same inputs resumes the same local and remote identities.

The remote runs are polled to completion and validated through Search Relevance Workbench. The final decision evidence is computed locally from the bounded result lists and human ratings.

## 7. Evidence and acceptance

The primary metric is NDCG@10. The module also computes judged coverage over the baseline and candidate result union and checks known-item regressions.

The default eligibility sequence is:

1. `STALE` if index evidence changed.
2. `PARTIAL` if judged coverage is below `1.0`.
3. `INCONCLUSIVE` if a known-item query regressed.
4. `INCONCLUSIVE` if NDCG improvement is below `0.01`.
5. `EXPLORATORY` if an LLM source has not passed calibration or the evidence otherwise qualifies but has not been accepted by a merchant.
6. `WINNER` only after judgment eligibility and explicit merchant acceptance.

Offline relevance evidence is not treated as evidence of revenue lift. Acceptance means the reviewer accepts this exact offline result as eligible for a separate activation decision. Acceptance alone does not change storefront search.

The evidence view reconstructs before-and-after product movement by document ID. If a product has since disappeared, it remains in the historical evidence as `Product unavailable`. The index is marked stale and proposal creation is blocked until the workflow is recaptured.

## 8. Evidence package

Proposal export requires an explicitly accepted `WINNER`. Immediately before export, the module rechecks the experiment, store, baseline hash, candidate hash, target alias, physical index, and current index evidence.

The downloaded JSON is canonical and content addressed. It contains the candidate transformation, immutable evidence identities, aggregate evidence, and warnings. It excludes approved query text. The original artifact schema still declares:

```json
{
  "target_type": "review_only",
  "application": {
    "supported": false
  }
}
```

There is no artifact import operation. Activation reads the already accepted, validated candidate and evidence from local persistence, so editing a downloaded JSON file cannot change storefront behavior.

## 9. Live activation and rollback

Activation is a separate POST action protected by the `apply_live_configuration` ACL. The activation service reloads the completed experiment and refuses the action unless all of these remain true:

- experiment state is `ACCEPTED`;
- evidence eligibility is `WINNER`;
- accepting administrator and time are present;
- experiment baseline, candidate, and SHA-256 identities match their persisted records;
- store, parent baseline, physical index, and index-evidence identities match exactly;
- a fresh evidence capture for the target alias has the same SHA-256 as the frozen baseline.

Apply and rollback forms include the current activation UUID shown to the operator. The repository checks that expected state inside the transaction and rejects missing, stale, or replayed form state. If the gate passes, the module appends an `APPLY` event and advances the store's current-state pointer in one database transaction. The event includes the store, accepted experiment, candidate, bounded transformation, candidate hash, index-evidence hash, target alias, actor, time, and previous activation UUID. The exact current candidate is not shown as actionable in Admin, and the repository rejects a duplicate apply. This preserves a meaningful rollback predecessor.

At storefront query time, the mapper plugin reads that store's current activation once per request. It applies only to the qualified `quick_search_container` surface; GraphQL and other mapper request types remain unchanged. `FIELD_BOOST` can only replace boosts in existing `fields`, `match`, `match_phrase`, and `match_phrase_prefix` structures. It cannot add a new index, pipeline, script, filter, or arbitrary clause. A missing state row means stock search. Any runtime read or validation failure is logged and returns the unchanged Mage-OS query.

Mage-OS can configure the quick-search toolbar twice during one page render. The early pass can expose only category orders and cache Name ascending before the search-result block later declares Relevance. The frontend bridge corrects that lifecycle boundary only for `catalogsearch_result_index`: a request with no explicit order uses Relevance descending from the first collection pass, while explicit Name, Price, ascending Relevance, category, and advanced-search behavior remain unchanged. This bridge does not rewrite the mapped OpenSearch query. It ensures the storefront displays the score order returned by the stock or activated query.

Rollback does not edit or delete the old event. It appends a `ROLLBACK` event containing the restored transformation and advances the pointer. If the applied candidate had no earlier Workbench state, rollback restores stock search. Repeating rollback acts as an undo because every event records the state it replaced.

The activation path is experimental. Production support and representative merchant usability qualification remain open.

## 10. Scheduling and remote cleanup

The default cron job runs every 15 minutes and checks approved snapshot schedules that are due. A per-schedule lock prevents overlapping preparation. A due schedule can only save a new local draft and advance its next-run time. Failures are logged and do not approve or run anything.

Scheduled work cannot:

- approve a snapshot;
- create human or paid judgments;
- run experiments;
- accept evidence;
- export evidence;
- activate or roll back storefront search.

The cleanup area is also preview only. It enumerates remote resources bound to local artifacts, reads each remote resource, and verifies deterministic ownership and exact content identity. It reports eligibility and reason codes. No remote delete controller or service is exposed.

## Storage and audit model

The module creates thirteen tables:

| Table | Purpose |
| --- | --- |
| `osrw_merchant_review` | Saved guided reviews, owner, store, optimistic revision, draft ratings, and workflow progress |
| `osrw_snapshot_schedule` | Approved draft-preparation policies and next-run state |
| `osrw_query_snapshot` | Draft and approved snapshot headers |
| `osrw_query_snapshot_entry` | Approved or draft query entries and curated metadata |
| `osrw_index_evidence` | Frozen alias, physical-index, mapping, settings, shard, and count evidence |
| `osrw_search_configuration` | Baseline and candidate templates and remote bindings |
| `osrw_human_rating` | Immutable human grades plus effective LLM ratings and explicit human overrides |
| `osrw_judgment_run` | Human or LLM run identity, authorization envelope, states, result, calibration, and remote bindings |
| `osrw_experiment` | Immutable experiment inputs, remote IDs, and local evidence |
| `osrw_proposal` | Canonical non-executable evidence packages |
| `osrw_live_activation` | Append-only apply and rollback events with exact evidence and prior-state identity |
| `osrw_live_state` | One current activation pointer and monotonic version per store |
| `osrw_audit_event` | Append-only actor, action, identity, result, and correlation records |

The live tables contain only bounded transformation, evidence, actor, and pointer state. The schema has no credential, provider token, raw vector, arbitrary query DSL, or connector secret storage.

## Permissions

The Magento ACL separates viewing from each material preparation or approval step:

- run saved guided merchant reviews;
- view status and results;
- preview query data;
- approve snapshots;
- curate ratings;
- manage configurations;
- run and accept experiments;
- export evidence packages;
- activate and roll back a live configuration;
- authorize an exact paid-judgment envelope;
- manage schedules and settings;
- preview owned remote resources.

All state-changing Admin actions use POST requests and Magento form-key validation.

## Operating limits

- At least five approved queries are required for baseline capture, candidate validation, and the rating queue.
- The normal human rating workflow evaluates five queries to depth ten; LLM calibration evaluates 20 queries and at least 100 pairs.
- An LLM envelope accepts at most 200 queries, depth ten, two configurations, 8,192 tokens per request, and three retries.
- Snapshot preview can select up to the policy's configured limit, while source reads are capped at 100,000 rows.
- A catalog reindex, alias switch, mapping change, settings change, shard change, or document-count change invalidates frozen index evidence.
- The module can create owned evaluation resources in OpenSearch and apply one locally persisted field-boost transformation at query time. It cannot mutate aliases, mappings, index settings, search pipelines, or arbitrary remote search configuration.
- Automatic LLM submission, production runtime support, production rollout, and revenue validation remain outside the qualified boundary.

## Verification

Run the local code gates:

```bash
composer test:unit
composer lint
composer analyse
```

See [CI fixtures](../dev/ci/README.md) for deterministic installed-system, OpenSearch, and security checks. [Test catalogs](TEST-CATALOGS.md) describes synthetic data, generated products, and the current large-catalog runner limitation.
