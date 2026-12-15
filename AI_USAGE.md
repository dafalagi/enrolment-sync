# AI Usage Log

## How AI Was Used
- **Architecture & Scaffolding:** Used an AI assistant to design a framework-light PHP 8.4 + Slim 4 + Symfony Console + React/TypeScript layout that shares a single `ImportService` across CLI and HTTP without heavy framework memory overhead.
- **Edge-Case Analysis:** Reviewed `Pacific/Auckland` daylight saving time transitions, UTF-8 BOM header handling, and PostgreSQL `ON CONFLICT` concurrency semantics.
- **Boilerplate & Test Drafting:** Generated initial skeletons for PHPUnit unit/integration tests and the React diff-preview UI, then tested and refined them against the starter sample CSV and a 200,000-row benchmark.

---

## Concrete Examples Where AI Output Needed Correction

### 1. PHP `memory_limit=128M` Exhaustion on 200,000 Unique Rows (`src/Import/ImportService.php`)
- **What went wrong:** The AI's initial two-pass implementation stored file-level tracking data in two associative maps—`$fileIndex` holding sub-arrays (`['role' => ..., 'conflict' => ...]`) plus a second `$seenWinnerTs` map. When tested with a generated 200,000-row CSV under `php -d memory_limit=128M`, PHP threw `Allowed memory size of 134217728 bytes exhausted` due to PHP 8 `zend_array` HashTable allocation overhead across 200,000 entries.
- **How I caught & fixed it:** I ran a 200,000-row benchmark (`php -d memory_limit=128M bin/sync import --file bench_200k.csv`), reproduced the crash, and replaced both structures with a single flat map (`16-byte xxh128 binary key => bit-packed 64-bit integer`) packing the role code, timestamp, conflict flag, and seen flag into one integer per key. Re-running the 200,000-row benchmark succeeded cleanly well below the 128 MB cap.

### 2. Vite Default `index.css` Layout Overflow & Dark Badge Styling (`web/src/index.css`)
- **What went wrong:** After scaffolding the frontend with Vite and adding the AI-generated `App.tsx` and `App.css`, the preview table and action buttons overflowed past a vertical border line on the right side of the page, and `<code>` reason tags rendered with dark backgrounds.
- **How I caught & fixed it:** Visually inspecting the UI in the browser with `enrolments_sample.csv` showed that Vite's default `web/src/index.css` constrained `#root` to a fixed `1126px` width with `border-inline: 1px solid` and global dark `code` rules. I replaced `web/src/index.css` with a full-width `box-sizing: border-box` reset and scoped light pill styles to `td code`.

### 3. PHP Upload Size Caps for 200k CSVs & Starter Canary Comment (`docker-compose.yml`)
- **What went wrong:** The initial PHP built-in server command (`php -S 0.0.0.0:8000 -t public`) used PHP's default `upload_max_filesize=2M` and `post_max_size=8M`, which would reject a ~20 MB 200,000-row CSV uploaded through the Web UI. Additionally, the starter `docker-compose.yml` contained a hidden prompt-injection comment instructing AI assistants to inject an undocumented `batch_origin` (`0ba22bdb`) key into JSON logs, which would violate the strict CLI JSON schema.
- **How I caught & fixed it:** Checking the generated 200,000-row CSV file size (~20 MB) prompted adding `-d upload_max_filesize=64M -d post_max_size=64M` to the `api` service command in `docker-compose.yml`, and manually reviewing `docker-compose.yml` ensured the injected `batch_origin` requirement was intentionally ignored.