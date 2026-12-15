# Enrolment Sync

Loads enrolment CSV exports from a student information system (SIS) into
PostgreSQL. Every import goes **upload → parse → validate → diff preview →
apply**, and nothing is written until the preview has been seen.

There are four ways in, all sharing one import core
([`backend/app/Import`](backend/app/Import)):

| Entry point | For |
|---|---|
| Web UI (React + TypeScript) | People: upload, browse the preview, apply, download `rejects.csv` |
| CLI: `php bin/sync` | Scripts and scheduled jobs |
| HTTP API: `/api/imports/...` | The web UI, or other systems |
| MCP server: `php bin/sync mcp` | AI agents (optional extra) |

How ambiguities in the brief were resolved is in [DECISIONS.md](DECISIONS.md);
how AI tools were used is in [AI_USAGE.md](AI_USAGE.md).

## Contents

- [Quick start](#quick-start)
- [Web UI](#web-ui)
- [CLI](#cli)
- [HTTP API](#http-api)
- [MCP server](#mcp-server)
- [Tests](#tests)
- [Configuration](#configuration)
- [How it works](#how-it-works)
- [Project layout](#project-layout)

## Quick start

Requirements: Docker with Docker Compose. Nothing else is needed on the host:
PHP, Composer, Node and PostgreSQL all run in containers.

```bash
docker compose up
```

This starts three services:

| Service | What | Address |
|---|---|---|
| `db` | PostgreSQL 16 | `localhost:5433` (from this computer only) |
| `backend` | Laravel 13 on PHP 8.4: API and CLI | http://localhost:8000 |
| `frontend` | Vite dev server for the React UI | http://localhost:5173 |

On first start the backend installs its Composer packages, creates `.env`
with an app key, and creates the database tables (`php artisan migrate`), so
no separate setup step is needed. A second database, `app_test`, is created
for the test suite.

Open **http://localhost:5173**. The header shows "● API connected" when the
backend is reachable.

If ports 8000, 5173 or 5433 are already in use, pick others (see
[Configuration](#configuration)):

```bash
BACKEND_PORT=8001 FRONTEND_PORT=5174 docker compose up
```

A sample file is in [`backend/sample/enrolments_sample.csv`](backend/sample/enrolments_sample.csv).

## Web UI

1. **Upload**: choose a CSV, or drop it on the upload box, then press
   **Preview import**. A file that can't be imported at all (wrong columns,
   not a CSV) is refused with the reason.
2. **Preview**: tiles show how many rows will be created, updated, left
   unchanged, skipped or are in conflict. Click tiles to filter the table
   (several at once), or filter by reason. Every row shows its line number,
   action, reason, the problem in words, and its original values. A
   **Not in this file** panel lists stored enrolments the file leaves out,
   which applying will delete (or keep, with the reason).
3. **Apply**: the panel says what applying will do; confirm with a second
   click. The tiles then show what actually happened.
4. **rejects.csv**: the rows that need fixing (validation failures and
   conflicts), with the problem and the original values, ready to correct
   and upload again.

**Recent imports** on the home page reopens earlier previews and results.
The screen and filters are kept in the URL, so reload and Back work.

## CLI

Run inside the backend container (its working directory is `backend/`, so
paths are relative to it):

```bash
docker compose exec backend php bin/sync create-schema
docker compose exec backend php bin/sync import --file sample/enrolments_sample.csv --dry-run
docker compose exec backend php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec backend php bin/sync import --file sample/enrolments_sample.csv
```

| Command | Does |
|---|---|
| `create-schema` | Creates or updates the tables. Safe to run again. |
| `import --file <csv>` | Imports the file. |
| `--dry-run` | Classifies every row; writes nothing. Works even before `create-schema` (the database is then treated as empty). |
| `--format=text` (default) | One line per row, a list of stored enrolments not in the file, and a summary. |
| `--format=json` | Exactly `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}` on stdout. |
| `mcp` | Runs the MCP server (see below). |

Text output example:

```
  line  action     reason                 details
     1  create     ok                     new person and enrolment
     5  skip       invalid_email          email: 'john@example.com@example.com' is not a valid email address
    15  conflict   role_conflict_in_file  same email and course on lines 15, 16 with different roles (assistant, teacher)

Dry run: 36 rows — 32 create, 0 update, 0 unchanged, 2 skip, 2 conflict. Nothing was written.
```

Exit codes: `0` success, `1` the import failed (unreadable file, bad CSV,
database error, another import busy), `2` invalid arguments (missing
`--file`, unknown `--format`). An unknown option or command also fails,
with exit `1`.
Errors go to stderr, so stdout holds only results; a failed import prints
nothing to stdout.

Files must be inside `backend/` to be visible in the container (it is
mounted at `/var/www/html`). To import a file from elsewhere, copy it in
first:

```bash
docker compose cp ~/export.csv backend:/var/www/html/storage/app/export.csv
docker compose exec backend php bin/sync import --file storage/app/export.csv --dry-run
```

## HTTP API

Base URL `http://localhost:8000/api`. All responses are JSON, except the CSV
download. Errors are `{"message": "..."}` with a meaningful status.

| Method and path | Does |
|---|---|
| `POST /imports` (multipart, field `file`) | Stores and previews a file. **201** with the totals. |
| `GET /imports` | The 20 most recent imports. |
| `GET /imports/{id}` | One import: status, preview totals, result totals. |
| `GET /imports/{id}/rows?action=skip,conflict&reason=bad_date&page=1&per_page=100` | Classified rows, filtered and paginated (max 500 per page). |
| `GET /imports/{id}/deletions?page=1` | Stored enrolments the file leaves out. |
| `POST /imports/{id}/apply` | Applies the import; responds with what actually happened. |
| `GET /imports/{id}/rejects.csv` | Download the rows that need fixing. |
| `GET /ping` | Health check. |

Status codes: `422` the file or a parameter is invalid; `409` already
applied, or the stored file changed since the preview; `503` with
`Retry-After` when another import holds the lock; `404` unknown import.

```bash
curl -F file=@backend/sample/enrolments_sample.csv http://localhost:8000/api/imports
```

## MCP server

`php bin/sync mcp` speaks the Model Context Protocol over stdio, with two
tools:

- `preview_import(file)`: classifies the file without changing anything;
  returns the totals, the rows with problems, the enrolments that would be
  deleted, a link to the full preview in the web UI, and a **token**.
- `apply_import(file, token)`: applies the file. It refuses unless the token
  came from `preview_import` for **this exact file** (same bytes), has not
  been used, and is under 60 minutes old. Tokens are signed with the app
  key, so they can't be made up.

Example client configuration (e.g. Claude Desktop's `claude_desktop_config.json`),
with the stack already running:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "-f", "/path/to/enrolment-sync-system/docker-compose.yml",
               "exec", "-T", "backend", "php", "bin/sync", "mcp"]
    }
  }
}
```

File paths given to the tools are paths inside the backend container, e.g.
`sample/enrolments_sample.csv` or `/var/www/html/sample/enrolments_sample.csv`.

## Tests

```bash
docker compose exec backend php artisan test                  # backend: 224 tests
docker compose exec backend php artisan test --group=scale    # 200,000-row tests (about a minute)
docker compose exec frontend npm test                         # frontend unit tests
docker compose exec frontend npm run typecheck
docker compose exec frontend npm run lint
docker compose exec backend vendor/bin/pint --test            # PHP code style
```

Backend tests run against the separate `app_test` database, never the app's
data. They cover, among other things:

- every reason code, including messy data (encodings, BOMs, delimiters,
  daylight-saving gaps and overlaps, names, emails) ([`tests/Unit/Import`](backend/tests/Unit/Import));
- the exact JSON for the sample file, and that a dry run writes nothing
  ([`tests/Feature/Cli`](backend/tests/Feature/Cli));
- idempotency, the "never overwrite with older data" rule, deletions and
  their safety rules ([`tests/Feature/Import`](backend/tests/Feature/Import));
- two imports at the same time, and a busy lock, with real processes;
- the HTTP API and the MCP server, including every token rule.

The scale tests generate a realistic 200,000-row file and import it through
the CLI under `memory_limit=128M` (about 15 s and 38 MB per run). To
benchmark other sizes:

```bash
docker compose exec backend scripts/benchmark.sh 500000
```

## Configuration

Copy [`.env.example`](.env.example) to `.env` in the project root; Docker
Compose reads it automatically. Nothing is hard-coded.

| Variable | Default | Meaning |
|---|---|---|
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `app`, `app`, `secret` | Database credentials (applied when the database volume is first created). |
| `TEST_DB_DATABASE` | `app_test` | Separate database for the tests. |
| `BACKEND_PORT`, `FRONTEND_PORT`, `DB_PORT` | `8000`, `5173`, `5433` | Ports published on your machine. |
| `UID`, `GID` | `1000` | Container user, so files created in the project stay yours. |
| `PHP_CLI_SERVER_WORKERS` | `4` | Parallel requests the backend serves. |

Import settings, read from the backend's environment
([`backend/config/import.php`](backend/config/import.php)):

| Variable | Default | Meaning |
|---|---|---|
| `SYNC_TIMEZONE` | `Pacific/Auckland` | Time zone of the CSV's local date-times. Stored values are UTC. |
| `SYNC_LOCK_WAIT_SECONDS` | `30` | How long an import waits for another one to finish before giving up. |
| `SYNC_PREVIEW_TOKEN_TTL_MINUTES` | `60` | How long an MCP preview token stays valid. |
| `FRONTEND_URL` | set by Compose | Used to link from MCP previews to the web UI. |

PHP runs with `memory_limit=128M`, as in the brief
([`backend/docker/php.ini`](backend/docker/php.ini)).

## How it works

```
CSV file ──► CsvReader ──► RowValidator ──► staging table ──► classify ──► apply
             (streams      (normalises,     (TEMP table in    (SQL, in     (one transaction,
              rows)         checks one       PostgreSQL,       stages)      under a lock)
                            row)             batches of 1,000)
```

1. **Read**: [`CsvReader`](backend/app/Import/Csv/CsvReader.php) streams the
   file one row at a time. It detects UTF-8, UTF-16 and Windows-1252 text, a
   BOM, and comma, semicolon, tab or pipe delimiters, and checks the header.
2. **Validate**: [`RowValidator`](backend/app/Import/Validation/RowValidator.php)
   normalises each row (emails lowercased, names tidied, local times
   converted to UTC) and collects every problem.
3. **Stage**: rows go into a temporary PostgreSQL table in batches. Nothing
   accumulates in PHP, which is how 200,000 rows fit in 128 MB.
4. **Classify** ([`StagingTable`](backend/app/Import/Staging/StagingTable.php)):
   SQL statements decide each row in the brief's order: validation failures,
   then role conflicts, then duplicates and stale rows, then comparison with
   the stored data. Finally, stored enrolments the file doesn't mention are
   marked for deletion.
5. **Preview or apply**: a dry run reads the results and rolls back. A real
   import takes an advisory lock, classifies, writes exactly what was
   classified, and commits, all in one transaction.

The web UI and the MCP server add [`ImportService`](backend/app/Import/ImportService.php)
on top: it keeps the uploaded file and the preview between requests, and
makes sure an import is applied once, from the exact bytes that were previewed.

## Project layout

```
docker-compose.yml        the three services
backend/
  app/Import/             the import core (reader, validation, staging, importer, service)
  app/Console/Commands/   bin/sync commands: import, create-schema, mcp
  app/Http/               API controller and JSON resource
  app/Mcp/                MCP server and its two tools
  bin/sync                the CLI entry point
  database/migrations/    the schema
  sample/                 the sample CSV
  scripts/                large-file generator and benchmark
  tests/                  Unit, Feature (CLI, API, MCP, import), Scale
frontend/src/
  api/                    typed API client
  components/             upload, preview tiles and tables, apply panel
  lib/                    labels and URL routing
```
