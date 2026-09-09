# Development and interface conventions

Start with [Contributing](../CONTRIBUTING.md) and the [CI fixture instructions](../dev/ci/README.md). [How it works](HOW-IT-WORKS.md) describes the application contracts and storage model.

## Admin surfaces

The guided **Marketing > Search Performance** screen is for saved merchant reviews. The advanced **Marketing > OpenSearch Relevance Workbench** screen exposes Readiness, Snapshot, Tune, Judge, Compare, and Activate. Keep the guided path focused on choosing searches, rating products, and deciding whether to retain or change search settings.

Use Magento Admin controls, tables, permissions, form behavior, and message language. The advanced workspace uses a charcoal context header, Magento orange for selection and primary actions, neutral backgrounds, and green for an active Workbench candidate. Use native warning and error treatments for failures.

## Workflow and content

- Show the selected store, current storefront state, workflow position, and next available action before secondary details.
- Derive progress from persisted, compatible evidence. Keep historical records visible even when they are no longer eligible for another operation.
- Present the primary action first. Put history, diagnostics, schedules, exports, and cleanup previews behind secondary disclosures.
- Keep evaluation acceptance separate from live activation. Show the preceding state and recovery action when a candidate is active.
- Use product names and SKUs as context for human ratings. Missing images or products must not erase historical evidence or imply inventory availability.
- Explain exclusions, stale evidence, partial results, and blocked actions in the panel where the operator can address them.

## Interaction and accessibility

The advanced workflow uses linked tabs and panels, arrow keys, Home and End navigation, and URL state for explicit tab selection. Form submissions return to the owning step. Candidate and snapshot selectors expose compatible combinations.

Group rating controls with fieldsets and legends. Use row headers for product context and sticky headings for long rating queues. Secondary disclosures expose their expanded state. Empty views explain which action supplies the missing input.

At narrow widths, stack controls and preserve complete labels. Keep wide tables inside their own scroll containers and prevent page-level overflow. Verify keyboard navigation, focus, desktop and narrow layouts, and browser errors after interface changes.

## Permissions and state

Every mutation uses POST, form-key validation, and the applicable ACL. Guided reviews also validate ownership, store, revision, and workflow stage. Concurrent or stale actions must not repeat a live change or overwrite newer ratings.

Live activation and paid judgments have separate permissions. An LLM preview is read-only; submission requires the exact envelope and a fresh authorization. Cron can prepare drafts and poll bound runs but cannot authorize or submit paid work. Connector credentials stay outside Magento.

An accepted candidate still requires fresh index evidence and a transactionally checked current live state before activation. Every apply or rollback records an immutable event. Storefront application is limited to basic catalog search and returns the unchanged query on a runtime read or validation failure.

## Source map

| Responsibility | Source |
| --- | --- |
| Guided review interface | [merchant.phtml](../view/adminhtml/templates/merchant.phtml), [merchant.js](../view/adminhtml/web/js/merchant.js), [merchant.css](../view/adminhtml/web/css/merchant.css) |
| Saved review workflow | [Model/Merchant](../Model/Merchant) |
| Advanced interface | [workbench.phtml](../view/adminhtml/templates/workbench.phtml), [workbench.js](../view/adminhtml/web/js/workbench.js), [workbench.css](../view/adminhtml/web/css/workbench.css) |
| Advanced view data | [Workbench block](../Block/Adminhtml/Workbench.php) |
| LLM submission and recovery | [LlmJudgmentService](../Model/Judgment/LlmJudgmentService.php), [LlmSubmissionReconciler](../Model/Judgment/LlmSubmissionReconciler.php) |
| Activation validation and persistence | [LiveActivationService](../Model/Activation/LiveActivationService.php), [LiveActivationRepository](../Model/Persistence/LiveActivationRepository.php) |
| Storefront query application | [CaptureMappedQuery](../Plugin/OpenSearch/CaptureMappedQuery.php) |
