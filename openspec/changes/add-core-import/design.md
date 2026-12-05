## Context

The core.import package specifies interruption and restart. U-BULK leaves later dump widths, keys and runtime unverified. A source-module adapter supplies a validated layout and canonical key function. The implementation uses synthetic layouts in tests.

## Goals / Non-Goals

Provide a bounded-memory, internal application entry point. Production dump formats, table mappings, endpoint design and changes to existing records belong to later packages.

## Decisions

- A trusted caller enters the authorized tenant context and supplies the source system, table, immutable snapshot identity and reader. Input order and decoding must be stable within a snapshot. The reader opens after the committed row count. The SequentialRows adapter scans the committed prefix of a freshly opened forward-only stream. A seekable reader can open directly at the saved position.
- Identify each record by tenant, the digest of the length-delimited system and table names, and the digest of the adapter's canonical string key. A composite key needs an unambiguous encoding from the adapter. Each snapshot has a separate checkpoint. A later snapshot that omits a key leaves the existing mapping intact.
- Fingerprint the ordered, typed fields of a recognized row using SHA-256. Encode null, boolean, integer and byte-string values with PHP scalar serialization, and floats with a type tag and big-endian binary64. An equal fingerprint is a replay. A different fingerprint creates a conflict linked to the accepted key, with the incoming fingerprint and input location. The accepted target and its fingerprint remain available until a source-specific resolution is approved.
- Serialize advancement under a checkpoint row lock. A database unique key arbitrates concurrent claims across snapshots. Invoke the historical writer inside the same default-connection transaction as the outcome and checkpoint update. It returns the destination ID for the durable mapping. The writer may record a transactional import audit and must suppress live business effects, including historical notifications and workflow events.
- Store quarantine locations and reason codes under the active tenant. Operators with access to the immutable source can retrieve the row by checkpoint and ordinal. Input payloads stay in that source.
- Checkpoints reference the published Identity tenant ID. Composite foreign keys on outcomes enforce checkpoint and conflict ownership within the same tenant and logical source.

## Risks / Trade-offs

An input changed in place invalidates its saved positions. The caller must give changed input or decoding a new snapshot identity. Choosing a key or estimating throughput for a real table requires evidence about that table.
