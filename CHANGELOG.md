# Changelog

## Unreleased

- Live queries: `Query::watch(Closure $callback, ?Closure $failure = null)`
  (and `ChildrenRelation::watch()`) deliver the rows now and again after each
  committed Nitro write that changes them, like Room's `Flow` or Drift's
  `watch()`. Every write through the connection (model saves and deletes,
  batches, `saveMany()`, `replaceMany()`, sync deltas, raw `execute()`,
  `executeMany()` and `transaction()`) marks the table it changed; only live
  queries of that table run again, once per commit (none on rollback), with at
  most one run in flight. Identical results are not delivered. Raw SQL whose
  table cannot be read from the statement refreshes every live query of the
  database. Changes made outside Nitro are not seen.
- The returned `Watch` implements the PAM Native `Disposable` (`dispose()`,
  or `Component::own()` to stop on unmount), so the minimum PAM Native is now
  1.40 (`^1.40`, was `^0.8 || ^0.9 || ^0.10 || ^1.0`). Apps on an older core
  keep resolving Nitro 0.5.5.

## 0.5.5 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.5.4 - 2026-11-17

- Fixed: schema reconciliation on SQLite 3.9 (Android 7.x), which lacks `pragma_table_info()`; Nitro falls back to the stored CREATE TABLE text instead of leaving queries waiting forever.

## 0.5.3 - Unreleased

- `Query::orderBy()` takes several sort keys: each call appends a key after
  the previous ones (`->orderBy('created_at')->orderBy('id')` compiles to
  `ORDER BY "created_at" ASC, "id" ASC`), and a list orders by every column in
  the same direction (`->orderBy(['created_at', 'id'], descending: true)`).
  `latest()` appends too. A repeated column, an empty list or a non-list array
  throws `InvalidArgumentException`. Behaviour change: a second `orderBy()`
  used to replace the first; it now breaks its ties.
- Upserts keep `INSERT OR REPLACE`. `INSERT ... ON CONFLICT(pk) DO UPDATE`
  would keep the rowid, but needs SQLite 3.24 and the Android `sqlite` module
  uses the platform library: 3.18 on API 26-27 and 3.22 on API 28-29 (3.24+
  from API 30 only), while PAM Native supports API 26. REPLACE gives a
  rewritten row a new rowid, so order by model columns with a unique last key
  (for example `created_at` then the primary key), never by rowid or by
  insertion order. Documented in `Sql::upsert()` and `docs/architecture.md`.

## 0.5.2 - 2026-10-05

- iOS: prepared statements are now reused natively (PAM Native 1.9.1 adds a
  per-database statement cache to the iOS SQLite module), so repeated
  upserts, `batch()` chunks and paged reads skip re-preparing SQL like on
  Android. No PHP API change; documented in `docs/architecture.md`.

## 0.5.1 - 2026-10-05

- Never exceed the PAM Native one-MiB bridge limit. Every write is measured
  before it crosses the bridge: payloads that fit a 768 KiB budget stay one
  native call; larger `batch()`, `replaceMany()`, `saveMany()`, delta and raw
  transactions are split transparently. Long chat histories saved with
  `replaceMany()` no longer fail with "Native module value is too large".
- Oversized transactions stay atomic: rows of every `INSERT ... VALUES`
  statement are staged under a random token in `nitro_staging_<width>` across
  as many calls as needed, then ONE final transaction runs the original
  statements in order (staged inserts become `INSERT ... SELECT`) and clears the
  staging rows. A failure at any step leaves the target tables untouched, so a
  `replaceMany()` scope is never half-replaced. Only oversized non-insert
  statements (for example thousands of raw `UPDATE` argument sets) fall back to
  ordered sequential transactions.
- Reads page when a result does not fit one bridge payload: `Query::get()`,
  `first()`, `Model::find()`, `Nitro::fetch()` and `Connection::query()` measure
  row sizes in one small query and read ordered `LIMIT`/`OFFSET` windows under
  the budget, splitting a window again if escaping still overflows. Results
  that fit keep the single-call path.
- Native failures are delivered to new optional `$failure` callbacks
  (`Nitro::batch()`, `fetch()`, `save()`, `delete()`, `deleteWhere()`,
  `saveMany()`, `replaceMany()`, `prepare()`, `createTable()`, `Query::get()`,
  `first()`, `Model::find()`/`save()`/`delete()`, `Connection` methods,
  `SyncQueue` and `DeltaApplier`) and are never thrown from inside a module
  result callback. Calls without a callback report to `Nitro::onFailure()`, or
  to the PHP error log when no handler is set.
- A single row larger than the bridge limit is reported as a failure before
  any native call instead of crashing.

## 0.5.0 - 2026-10-05

- Boot schema reconciliation is fingerprint-gated: per-table fingerprints of
  columns, migration defaults and indexes live in `nitro_meta`. An unchanged
  schema costs one native query per `Nitro::prepare()` (zero when the process
  already verified it) instead of `CREATE TABLE` + `PRAGMA table_info` + one
  call per index/column per model (48 sequential calls for nine models).
- Changed schemas apply every `CREATE TABLE`, `ALTER TABLE ADD COLUMN`,
  `CREATE INDEX` and fingerprint write in one atomic native transaction.
- Fix fresh installs on pooled Android connections: `PRAGMA table_info` could
  report a stale, empty schema right after `CREATE TABLE` and trigger
  `duplicate column name` failures. Column inspection now reads through
  `sqlite_master`, pinned to the current schema cookie.
- Add `Nitro::batch()` and the fluent `Batch` builder: saves, deletes, scoped
  deletes, snapshot replacements and raw statements in one native transaction,
  coalescing consecutive identical statements into one prepared statement.
- Add `Nitro::fetch()`: several bounded model queries in one native call and
  one module result, keyed like the input and preserving each query's order.
- Model upserts, sync cursors and the mutation outbox use `INSERT OR REPLACE` /
  `INSERT OR IGNORE`, so writes work on SQLite 3.18 (Android 8-10) where
  `ON CONFLICT` clauses are unavailable.
- `Nitro::createTable()` uses the same single-transaction reconciliation.
- Upsert SQL is memoized per model and generated deterministically so native
  statement caches are reused.

## 0.4.1 - 2026-08-25

- Support PAM Native 1.x.

## 0.4.0 - 2026-08-23

- Support PAM Native 0.8 on PHP 8.5.

## 0.3.3 - 2026-08-03

- Added the durable offline mutation outbox with idempotency keys, bounded
  payloads, due-work pagination, acknowledgements, exponential retries and
  terminal failure state.
- Added sequential integer-backed mutation operation/state and conflict policy
  enums plus deterministic conflict resolution.
- Added atomic remote delta application with bounded tombstone chunks and
  scoped opaque cursor persistence.
- Require and certify PAM Native 0.6.2.

## 0.3.1 - 2026-07-29

- Infer nullable columns from nullable PHP property types, including enums.

## 0.3.0 - 2026-07-29

- Add primary-key model deletion and explicitly scoped bulk deletion.

## 0.2.0 - 2026-07-29

- Add `Nitro::replaceMany()` for atomic scoped collection snapshots.
- Delete stale scoped rows and upsert as many as 9,999 replacements through
  one bridge call, one native transaction, and a reused prepared statement.
- Require PAM Native 0.5.13 for heterogeneous native SQLite transactions.

## 0.1.0 - 2026-07-28

- Add attribute-driven models with typed fields, integer enums, primary keys,
  automatic indexes, hydration, and lazy children relations.
- Add immutable bounded queries and asynchronous model lookup.
- Add single-record upsert and `saveMany()` through PAM Native's prepared,
  transactional SQLite bulk-write path.
- Add Android/iOS WAL profile, schema creation, strict static analysis, and
  reproducible performance documentation.
- Validate the initial ZeChat offline migration on a physical Galaxy S23
  Ultra.
