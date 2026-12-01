# Changelog

## Unreleased: initial 1.0 release

### Capabilities

- Saved merchant reviews for five searches, human product ratings, comparison, and a bounded product-name weighting proposal.
- Advanced query snapshots, native baseline capture, field-boost candidates, human judgments, offline experiments, and evidence export.
- Explicit activation and rollback with separate permissions, immutable audit events, and current-state checks.
- Store-view isolation, privacy filtering, stale-index rejection, product movement evidence, and scheduled local drafts.
- Optional LLM preview, authorization, polling, human calibration, and overrides using an experimental runtime.

### Corrections included

- Stale or replayed expert activation and rollback forms are rejected against the current live state.
- Timed-out, failed-shard, prematurely terminated, or incomplete search responses cannot become evaluation evidence.
- A persisted submission claim and disabled transport retries prevent repeated paid creation for an uncertain LLM run. Read-only recovery requires one exact matching remote identity.
- Polling preserves terminal calibration states and rejects stale database writes.
- Privacy policy `osrw-privacy-v2` excludes email addresses embedded in search phrases.

### Compatibility

- Composer accepts Mage-OS 3.4 to 4.0, and the installed qualification runs on Mage-OS 3.4.0 and 4.0.0.

### Upgrade notes and limitations

Run `setup:upgrade` after updating the module. Earlier unbound LLM authorizations are quarantined as `SUBMISSION_UNKNOWN`; they require outcome investigation before replacement work. Existing approved snapshots keep their original identities and need disclosure review. See [Installation and recovery](docs/INSTALLATION.md).

LLM judgments remain disabled by default. The custom runtime has no production support commitment, call and token estimates do not enforce provider spending caps, and representative provider calibration and merchant usability qualification remain open. See [LLM operations](docs/LLM-OPERATIONS.md).
