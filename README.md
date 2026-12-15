# Enrolment Sync

A PHP 8.4, PostgreSQL 16, and React (TypeScript) application for validating, diff-previewing, and idempotently syncing student and staff enrolment CSV files across a shared domain core.

## Architecture

- **Shared Domain & Import Core (`src/`):**
  - `src/Domain/`: Strict validation, normalization (`Pacific/Auckland` local wall time to `UTC`), and typed `Action` / `Reason` outcomes.
  - `src/Import/`: Two-pass streaming CSV reader (`CsvReader`) and memory-bounded diff/import engine (`ImportService`) engineered to process 200,000 rows under `PHP memory_limit=128M`.
  - `src/Persistence/`: PostgreSQL 16 schema manager (`SchemaManager`) and transactional repository (`EnrolmentRepository`) using advisory locks and atomic `ON CONFLICT` upserts.
- **CLI (`bin/sync`):** Symfony Console entrypoint supporting `create-schema` and `import --file <csv> [--dry-run] [--format=json|text]`.
- **HTTP API (`public/index.php`):** Thin Slim 4 REST layer wrapping `ImportService` for CSV preview, action filtering, database apply, and `rejects.csv` download.
- **Web UI (`web/`):** React + TypeScript (Vite) single-page interface for uploading CSVs, inspecting summary counts and filtered diff rows, applying changes, and downloading `rejects.csv`.
- **Tests (`tests/`):** PHPUnit 11 unit tests (`tests/Unit`) and PostgreSQL integration tests (`tests/Integration`).

---

## Quick Start (Docker)

1. Build and start PostgreSQL 16, the PHP 8.4 API, and the React frontend:
   ```bash
   docker compose up --build -d