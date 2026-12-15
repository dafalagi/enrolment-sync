# Design Decisions & Ambiguity Resolutions

This document records how ambiguities, messy-data edge cases, and architectural trade-offs in the Enrolment Sync specification were resolved.

---

## 1. Natural Key & Field Normalization
- **Composite Natural Key:** An enrolment record is uniquely identified by `(email, course_code)`.
- **Email Normalization:** Trimmed and lowercased (`mb_strtolower(trim($email), 'UTF-8')`). Plus-addressing (e.g., `user+tag@example.com`) is preserved intact.
- **Course Code Normalization:** Trimmed, consecutive internal spaces collapsed to a single space, and uppercased (e.g., `" cs101 "` -> `"CS101"`). No rigid regex format is enforced because the spec defines no course catalog or format pattern; blank or whitespace-only values fail with `missing_field`.
- **Display Names (`first_name`, `last_name`):** Optional fields. Leading/trailing whitespace is trimmed and consecutive internal spaces are collapsed (`"  Alice   Marie "` -> `"Alice Marie"`), while preserving Unicode characters, apostrophes, and hyphens.
- **Enum Normalization:** `role` and `status` are trimmed and lowercased before validation (`" Student "` -> `"student"`).

---

## 2. Validation Order & Reason Codes
Row-level validation executes before any file-level deduplication or database lookup so malformed rows never participate in conflict or stale checks:

1. **`missing_field` (`skip`):** Any required column (`email`, `course_code`, `role`, `status`, `source_updated_at`) is empty or whitespace-only. (`first_name`, `last_name`, `starts_at`, and `ends_at` are optional/nullable.)
2. **`invalid_email` (`skip`):** Fails `FILTER_VALIDATE_EMAIL` after normalization.
3. **`invalid_role` / `invalid_status` (`skip`):** Explicit reason codes added for unrecognized values outside `role ∈ {student, teacher, assistant}` or `status ∈ {active, suspended}`.
4. **`bad_date` (`skip`):** Input timestamps are interpreted as local `Pacific/Auckland` wall time (`YYYY-MM-DD HH:MM:SS`, `YYYY-MM-DDTHH:MM:SS`, or minute-precision variants) **without** timezone offsets. Strings carrying explicit offsets (`Z`, `+13:00`) or falling inside a `Pacific/Auckland` DST spring-forward gap (non-existent local clock time) are rejected as `bad_date`. All valid timestamps are converted to and persisted in `UTC` (`TIMESTAMPTZ`).
5. **`ends_before_start` (`skip`):** Triggered when both `starts_at` and `ends_at` are provided and `ends_at < starts_at`. Equal start and end timestamps are permitted.

---

## 3. File-Level Deduplication & Conflict Precedence
- **Role Conflict Quarantine (`role_conflict_in_file` -> `conflict`):** If a CSV contains multiple valid rows with the same `(email, course_code)` but differing roles, **all** rows for that key are classified as `conflict` (`role_conflict_in_file`) and excluded from database writes rather than arbitrarily picking whichever role appeared earlier in the file.
- **Same-Role Repeats (`first wins`):** When multiple valid rows share `(email, course_code)` with the same role, the first valid occurrence is kept as the candidate row. Subsequent occurrences for that key are skipped with:
  - `stale_source` (`skip`) if their `source_updated_at` is strictly older than the first valid row's timestamp.
  - `duplicate_in_file` (`skip`) if their `source_updated_at` is equal to or newer than the first valid row's timestamp.
- **CSV Line Numbering:** Line numbers are 1-based data row indices excluding the header row, ignoring completely blank lines. UTF-8 BOM bytes (`\xEF\xBB\xBF`) on the first header column are stripped automatically.

---

## 4. Database Idempotency, Stale Data Guard & Concurrency
- **Database Stale Protection (`stale_source` -> `skip`):** If a candidate row's `source_updated_at` is strictly older than the existing database record's `source_updated_at`, it is skipped and never overwrites newer stored data.
- **Idempotency (`unchanged`):** If a candidate row has `source_updated_at >= db.source_updated_at` and all normalized fields (`first_name`, `last_name`, `role`, `starts_at`, `ends_at`, `status`, `source_updated_at`) match the stored row, it is classified as `unchanged` and omitted from the upsert batch. Re-importing an applied file produces zero database mutations.
- **Partial Imports:** Records absent from an imported CSV are left untouched in PostgreSQL (files may represent incremental or single-course exports).
- **Concurrency Safety:** Write runs wrap execution in a PostgreSQL transaction protected by a transaction-scoped advisory lock (`pg_advisory_xact_lock(hashtext('enrolment_sync_import'))`) paired with an atomic `INSERT ... ON CONFLICT (email, course_code) DO UPDATE ... WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at` guard.

---

## 5. Performance & `memory_limit=128M` Strategy (200,000 Rows)
- **Two-Pass Streaming (`fgetcsv` + PHP `Generator`):**
  - **Pass 1:** Streams the CSV line-by-line to index valid `(email, course_code)` keys using compact 16-byte `xxh128` binary hashes mapped to a single bit-packed 64-bit integer (encoding role code, first-seen Unix timestamp, conflict flag, and seen flag). This avoids PHP sub-array HashTable overhead and keeps peak RAM around ~22 MB even on 200,000 unique rows.
  - **Pass 2:** Streams validation, diffing, and database upserts in batched chunks without buffering the entire CSV in memory. CLI `--format=json` streams JSON objects incrementally to `stdout`.
- **Web UI Large-File Handling:** `/api/preview` computes exact summary counts across all rows in the uploaded CSV while capping the JSON preview table payload to the first 500 matching rows per filter tab so the browser stays responsive on 200,000-row files. `/api/rejects/{id}` streams all `skip` and `conflict` rows via `php://temp`.

---

## 6. Omitted Optional Feature
- **MCP Server:** Omitted to focus time on test coverage, 200,000-row `128M` memory reliability, and end-to-end Docker/Web UI polish.