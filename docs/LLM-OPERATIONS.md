# Optional LLM judgments and operations

LLM judgments are experimental and disabled by default. Start with the human workflow in [Installation](INSTALLATION.md). Connector credentials and provider transport belong to OpenSearch ML Commons; Magento stores deployed-model metadata, disclosure settings, authorization, and evidence.

## Runtime requirements and limits

The pinned OpenSearch 3.8.0 distribution has a Search Relevance runtime dependency failure during remote-model prediction. [Dockerfile.llm](../Test/Fixture/OpenSearch/Dockerfile.llm) builds a derivative that copies `slf4j-api-1.7.36.jar` from ML Commons into the Search Relevance plugin and includes its [MIT notice](../Test/Fixture/OpenSearch/SLF4J-LICENSE.txt). It does not patch plugin classes.

The derivative remains `REVIEW_CANDIDATE`. Deterministic runtime and security fixtures cover success, partial output, failure, timeout, cache behavior, and restart behavior. They use a local stub and do not establish real-provider performance, billing enforcement, or production support.

Current limitations:

- Runtime stewardship, an accepted immutable distribution, and production support remain open.
- Representative provider-backed Admin acceptance and human calibration remain open.
- Calibration requires at least 20 queries, 100 human-reviewed query-document pairs, quadratic weighted kappa of at least 0.60, and no gross known-item failure. Human overrides take precedence for the exact pair.
- Uncalibrated, partial, failed, interrupted, stale, or mismatched judgments cannot produce a winning experiment.
- Tagged Search Relevance 3.8 can reuse cache entries across changed model or document context. The module freezes stricter identities and defaults to `overwriteCache=true` for a new envelope.
- OpenSearch does not resume the in-memory judgment task after a restart. Provider calls already accepted cannot be reliably cancelled.
- Token, call, retry, and spend figures are estimates. Provider and connector settings enforce their own limits.

## Reproducible fixture artifact

| Input | Pinned identity |
| --- | --- |
| OpenSearch base | `opensearchproject/opensearch:3.8.0@sha256:bcc1797519726ceb6d651d4a3e60b7c30da91793914a8dfe75fd441d4f641509` |
| Search Relevance / ML Commons | `3.8.0.0` |
| SLF4J JAR SHA-256 | `d3ef575e3e4979678dc01bf1dcce51021493b4d11fb7f1be8ad982877c16a1c0` |
| SLF4J notice SHA-256 | `869975aef7b55c1b9dc0b0d65f8c3bf4e6c637b60bc5dd918b48893886d28da1` |

[CI instructions](../dev/ci/README.md#optional-llm-runtime) describe the build, retained image identity, and opt-in catalogs. The installed fixture checks the exact local image ID, JAR, and license hashes before startup. A build on another architecture can have a different image identity and needs its own qualification; do not bypass the check by retagging it.

For an operational deployment, retain the immutable image, exact module commit, owner, installation time, and rollback target. A mutable image tag alone does not identify an accepted artifact.

## Installation

1. Keep connector creation, provider endpoint, and connector credentials in OpenSearch ML Commons. Do not copy a provider key into Magento configuration, source control, command history, or an evidence package.
2. Deploy the exact reviewed image to a dedicated private-lab OpenSearch node or cluster.
3. Use the [security fixture roles](../dev/ci/README.md#opensearch-permissions) as API-contract references. Configure the application principal for its actual catalog reads and judgment recovery; the isolated LLM fixture role alone does not cover the full application.
4. Register and deploy an approved model in ML Commons. Record its deployed model ID, display name, provider, owner, and retirement date.
5. In Magento Admin, configure `Stores > Configuration > Catalog > OpenSearch Relevance Workbench > Private Lab LLM Judgments`:
   - enable the reviewed lab workflow;
   - enter one allowlisted deployed model per line as `model-id|display name|provider`;
   - review the frozen prompt;
   - choose only `name` and, when required, `sku` as disclosed fields;
   - set token, retry, and interruption bounds.
6. Grant `Authorize Paid Judgments` only to the operator who may approve the exact preview envelope. Viewing or managing other Workbench settings does not imply spend authorization.
7. Run preflight and verify the OpenSearch capability plus the explicit lab configuration before exposing the action to a reviewer.

## Run contract

Every run begins with a preview. The preview freezes the model, prompt, disclosed fields, cache identity, query count, result depth, token bound, retry bound, estimated maximum calls and tokens, optional estimated spend, snapshot, configurations, and index evidence. Submission requires the exact preview SHA-256 and a fresh administrator authorization.

The authorization cannot reliably cancel calls already accepted by OpenSearch. Disabling the Magento setting prevents new previews and submissions but does not stop an in-flight remote task.

Cron polls existing runs every five minutes. It cannot authorize or submit one. A completed run remains ineligible until a compatible human calibration is recorded. A partial, failed, interrupted, stale, or identity-mismatched run never becomes decision eligible.

## Uncertain submission recovery

Before contacting the paid endpoint, the module commits one submission claim for the frozen run. It records `SUBMISSION_UNKNOWN` until the remote ID and processing state can be saved together. Concurrent requests and retries cannot claim that run again. Paid judgment creation also disables the OpenSearch PHP transport retry, so a second request cannot be hidden inside a single client call. A lost response, process crash, or local persistence failure therefore does not permit another paid request.

Use **Refresh** on the existing run to recover its remote ID. Recovery only searches; it does not create a judgment. It requires exactly one complete search result whose owned name and full model, prompt, query-set, configuration, field, depth, token, and cache metadata match the frozen authorization. No match, multiple matches, partial search results, or mismatched metadata leave the run blocked. Search Relevance can replace metadata with an error message on remote failure; those runs need private operator investigation because automatic identity verification is no longer possible.

Do not change inputs merely to obtain a new envelope for an uncertain run. Confirm the original request's provider and OpenSearch outcome before separately authorizing replacement work. Cron continues to poll bound processing runs; uncertain submissions require the explicit read-only Refresh action.

On upgrade, a data patch quarantines older unbound `AUTHORIZED` rows as `SUBMISSION_UNKNOWN`. Earlier versions could have sent their requests already. The patch does not retry them or alter their original authorization. Terminal calibration states are preserved by both the polling service and a conditional database write, including when a poll started before calibration finished.

## Cost estimates and enforcement

The Admin envelope describes work derived from the selected queries, depth, token value, and declared retry count. The connector enforces its own runtime policy; changing the Magento retry setting does not change that policy. Verify the two together before authorizing work.

The normal model setting accepts only model ID, display name, and provider label. It does not supply pricing metadata, so the Admin spend estimate is normally unavailable. Even when a custom integration supplies pricing metadata, the calculated amount is an estimate, not a provider billing cap. Configure provider-side spending controls and verify input/output token accounting separately. This remains an open provider-backed acceptance requirement.

## Restart and outage behavior

Search Relevance 3.8 starts LLM judgment work in memory after persisting `PROCESSING`. An OpenSearch restart does not resume that task. The persisted remote record can remain `PROCESSING` indefinitely.

The Workbench response is deliberate:

- before the configured deadline, show `REMOTE_PROCESSING`;
- after the deadline, record `INTERRUPTED` and block decision use;
- do not fabricate a terminal remote result;
- do not automatically resubmit;
- require a new exact preview and authorization for another paid run.

Connector retry behavior is also bounded. The reviewed ML Commons version defaults to zero retries and a 30-second read timeout unless the connector configuration says otherwise. The Workbench preview includes the accepted retry limit and deadline, but the OpenSearch connector remains the runtime enforcement point.

## Logging and sensitive data

Keep OpenSearch, ML Commons, and Search Relevance logging at normal operational levels. Do not enable ML Commons or connector `DEBUG` logging in an environment containing representative queries or product context. Debug payloads can include the provider request, query text, disclosed product names, SKUs, endpoint details, and model output.

Treat the following as sensitive operational data even though they are not credentials:

- raw search terms;
- disclosed product context;
- model prompts and responses;
- disagreement details;
- remote model, connector, query-set, configuration, and judgment IDs.

Evidence exports remain content addressed and exclude approved query text. OpenSearch and provider log retention must be reviewed separately.

## Upgrade

An OpenSearch, Search Relevance, ML Commons, JAR, base-image, prompt, model, connector, or module change creates a new qualification identity.

Before upgrading:

1. retain the current immutable image and configuration as the rollback target;
2. stop new paid authorizations;
3. allow active work to reach a terminal state or record it as interrupted;
4. back up Magento Workbench tables and OpenSearch operational configuration;
5. build the new artifact reproducibly and run the complete runtime, security, human regression, installed Mage-OS, and calibration catalogs;
6. compare dependency licenses and least-privilege actions;
7. obtain explicit acceptance for the new artifact before changing the environment.

Changing only a tag without a digest comparison is not an upgrade procedure.

## Disable and rollback

To stop new LLM work, disable the reviewed workflow in Magento configuration and remove `Authorize Paid Judgments` from operator roles. Preserve run, authorization, result, calibration, and audit records.

To roll back the runtime, stop new submissions, classify nonterminal runs, switch OpenSearch back to the retained prior immutable image, and rerun the human workflow smoke test. Runtime rollback is separate from Workbench live-search rollback. The latter restores the previous storefront field-boost state and does not change the OpenSearch image.

## Uninstall and retirement

Module disable or uninstall does not imply remote-resource deletion. The application exposes exact-identity cleanup preview only. Before retirement:

1. disable new authorizations;
2. inventory all bound query sets, configurations, judgments, experiments, models, model groups, and connectors;
3. export the required audit and calibration evidence under the approved retention policy;
4. prepare an exact deletion list and inverse or restore plan;
5. obtain separate approval for remote deletion;
6. delete only identities that still match the recorded owner, name, type, and content;
7. remove the candidate image only after no retained environment depends on its digest.

Do not let Magento uninstall scripts delete remote OpenSearch resources or provider credentials.

Before any candidate image removal, run the local dependency preflight with the real operational owner:

```bash
OSRW_RUNTIME_RETIREMENT_OWNER='Named operator' \
dev/ci/preview-llm-runtime-retirement.sh
```

`LOCAL_PRECHECK_PASS` confirms only the exact local image identity, a supplied owner, and zero local running or stopped containers using that image. It does not inventory other hosts or approve removal. `BLOCKED_OWNER_OPEN` and `BLOCKED_DEPENDENT_CONTAINERS` are stop conditions. The preflight performs no image or remote-resource deletion; retain separate approval for the exact retirement target after completing the external dependency inventory.

## Incident checklist

When a run is stuck, partial, or unexpectedly expensive:

1. stop new authorizations without deleting evidence;
2. record the local run UUID, remote judgment ID, envelope SHA-256, model ID, state, deadline, call bound, and actor;
3. inspect normal-level OpenSearch and provider telemetry without enabling debug payload logging;
4. compare the remote state with the local deadline policy;
5. mark expired processing work interrupted rather than complete;
6. preserve the exact failed or unrated documents and reason codes;
7. require a new preview and authorization before any resubmission;
8. open a new runtime review if observed behavior differs from the recorded contract.

## Qualification evidence

Keep completed provider, calibration, and operations records in a private evidence store. The [generic JSON examples and read-only validators](../dev/ci/README.md#private-qualification-records) bind artifact, authorization, result, failure, and preservation evidence without submitting work or changing services. Their historical `phase-2` filenames are schema/tool identities, not a release roadmap.

A passing record validator establishes internal consistency only. Runtime ownership, representative calibration, external dependency inventory, and an explicit acceptance decision still require review of the actual evidence.
