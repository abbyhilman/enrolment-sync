# Enrolment Sync

SIS CSV enrolment synchronisation with a shared PHP core, PostgreSQL 16, and a React/TypeScript Vite frontend.

## Current scope

The local import workflow is implemented and verified:

- React/TypeScript responsive UI: upload or try the supplied sample, review counts, search/filter/paginate, inspect field differences, apply, and download rejected rows.
- Full-width horizontal import progress, responsive grid details dialog with keyboard/focus support, and shared data-loading skeletons for preview, records, and apply. Motion respects reduced-motion preferences.
- One shared PHP core for CLI and HTTP: bounded streaming CSV parsing, Unicode normalisation, Auckland-to-UTC conversion, whole-file conflicts, PostgreSQL diffing, and atomic upsert-only application.
- Strict machine-readable CLI dry run, newer-source protection, identical re-import idempotency, stale-preview rejection, and idempotent API retries.
- Optional stdio MCP server with preview-before-apply tokens, the same shared core, and automated subprocess tests.
- PostgreSQL 16 schema, PHP 8.4, Node 22, and Docker Compose. Schema is installed idempotently on API startup.

A local Git baseline, independent clone-based reviewer rehearsal, and source-package audit have passed. The repository is hosted privately at [abbyhilman/enrolment-sync](https://github.com/abbyhilman/enrolment-sync). Reviewer invitations are pending the reviewer's GitHub username.

## Run with Docker

Prerequisite: Docker Engine with Compose. On Ubuntu, see the [official Docker installation guide](https://docs.docker.com/engine/install/ubuntu/).

From this directory:

```sh
cp .env.example .env
# Set DB_HOST_PORT=5433 if port 5432 is already occupied.
# APP_SECRET is reserved; apply uses a separate random capability per preview.
docker compose up -d --build
docker compose logs -f api web
```

First startup installs dependencies from `composer.lock` and `web/package-lock.json`; allow that to finish. PHP dependencies and frontend dependencies live in the `api_vendor` and `web_node_modules` named volumes. Source remains bind-mounted so edits take effect locally. The database persists in `dbdata`.

Open <http://localhost:5173> and click **Try sample CSV** or **Choose CSV file**. Review the changes, optionally inspect rejected records, then apply. The header shows the live connection state. Direct health endpoint: <http://localhost:8080/api/health>. Both should report `{"status":"ok","db":"connected"}`.

The API startup creates the schema. You can also run the idempotent installer explicitly:

```sh
docker compose exec -T api php bin/sync create-schema
```

Repeating that command preserves existing data. `docker compose stop` stops the app while retaining data and dependencies. `docker compose up -d` starts it again. Do not remove database volumes merely to restart the application.

## Test

```sh
docker compose exec -T api composer validate --strict
docker compose exec -T api composer check
docker compose exec -T api composer test:smoke
docker compose exec -T web npm run typecheck
docker compose exec -T web npm test
docker compose exec -T web npm run build
```

`composer check` runs PHPCS (PSR-12), PHPStan (level 8), and PHPUnit. Database tests use `DB_TEST_NAME` (default `sync_test`) and reset its public schema. A guard rejects using the primary `DB_NAME` as the test database. Run tests only against a disposable local database instance.

PHPStan has a separate 512M development-tool budget because its first uncached analysis exceeded the application's 128M default during reviewer rehearsal. This does not raise the importer memory limit; `composer benchmark` explicitly runs the importer under 128M.

On an empty database, the sample produces 36 records: 32 creates, 2 skipped records, and 2 conflicts. Importing it again produces 32 unchanged records and the same four rejected records. The smoke test generates 5,000 records with opposing roles at records 1 and 5,000; it runs at `memory_limit=32M`, streams all results, asserts counts, and prints measured PHP peak memory and elapsed time. For the full benchmark, run `docker compose exec -T api composer benchmark`. It creates/resets only the isolated `sync_benchmark` database, validates every output record/reason, checks temporary-workspace cleanup, and removes its generated files afterwards.

## CLI and HTTP API

```sh
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --format=text
```

JSON stdout contains only `{"rows":[{"line":1,"action":"create","reason":"ok"}]}` with one result per logical data record, in input order. Operational errors go to stderr. Exit codes: 0 completed (including rejected rows), 1 operational failure, 2 bad arguments or malformed/unreadable CSV. Dry run uses a read-only, repeatable PostgreSQL snapshot and performs no PostgreSQL writes. Temporary local files are still used.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/health` | Database connection status |
| GET | `/api/sample.csv` | Included sample CSV |
| POST | `/api/imports/preview` | Multipart field `file`, max 100 MB; returns preview ID/token, summary and first page |
| GET | `/api/imports/{id}/rows` | `action`, `reason`, `q`, `page`, `per_page` (1–200); includes field-level changes |
| POST | `/api/imports/{id}/apply` | JSON `{"preview_token":"..."}`; atomic apply, idempotent retry |
| GET | `/api/imports/{id}/rejects.csv` | All skipped/conflicted rows, diagnostic columns and original input fields |

Wrong preview tokens return 403, changed database/file state returns 409, expired previews return 404, and invalid CSV returns 422. Retry a network-interrupted apply with the same preview ID/token. If the database changed, refresh the preview and review it again. Preview workspaces expire after two hours by default; opportunistic cleanup removes up to 20 expired, unlocked workspaces per request. Keep the app local: authentication and production hosting are outside this challenge's scope.

## Verified results (2026-12-14)

The latest rehearsal used an independent local Git clone of baseline `e86ccc82677617fd1e96094e704245176cde003d`. It passed Composer validation, PHPCS, PHPStan level 8, 83 PHPUnit tests (452 assertions on the recorded run), the 5,000-row/32M smoke, TypeScript, all 11 Vitest tests, and Vite build. The PHP tests include real HTTP uploads, CLI/API parity against initial and populated database states, rollback injection, five rounds of two real concurrent CLI writers, token/retry/stale checks, formula-safe CSV export, and TTL cleanup with a locked preview. Assertion counts can vary with concurrency polling. Evidence is retained in the supplied handoff's `../../local-runtime/git-rehearsal.log`; the previous clean-directory run remains in `rehearsal.log`.

A 200,000-record benchmark at PHP `memory_limit=128M` completed both strict JSON dry run and actual apply; each returned 199,991 creates, 7 skipped records, and 2 distant conflicts. In the latest Git-clone run, dry run took 10.790 seconds with 4,194,304 peak PHP bytes; apply took 17.541 seconds with 6,291,456 peak PHP bytes. Every row/reason and workspace cleanup assertion passed. Exact output is in `../../local-runtime/git-rehearsal.log` in the supplied handoff; earlier runs remain in `rehearsal.log` and `benchmark.log`. PHP peak allocation does not include PostgreSQL or OS/native-process memory.

The latest UI checks at 1600/1024/390/320 px verified aligned content edges, stable table columns, details actions at the right edge, balanced mobile summary rows, responsive modal scrolling, and no page overflow. Escape restored focus after inspecting a long email. The isolated reviewer UI also previewed the sample and saved its 32 eligible records with no captured console errors/warnings. Touch hardware, virtual keyboards, and screen-reader software were not tested. The earlier browser automation download listener stalled; the HTTP response, CSV contents, download URL, and Content-Disposition are covered independently.

The Git clone used `--no-hardlinks`; all 79 tracked files matched the audited baseline byte-for-byte. Local `.env`, dependencies, caches, preview data, planning documents, and original attachments were excluded. Fresh Compose database/dependency volumes and separate host ports were used. Schema creation was repeated, strict sample dry-run JSON was validated on an empty database, and counts/revision were unchanged by the dry run. Main development database counts/revision stayed unchanged throughout. The browser preview/details/apply flow saved 32 sample records only in the disposable reviewer database, with no captured console warnings/errors. Temporary reviewer containers/volumes were removed after verification. Subsequent changes record this evidence in documentation; executable/configuration files retain the tested baseline content.

## Local history and offline review

Git history starts with one honest baseline of the already-implemented application, followed by the clone-verification documentation change. Earlier implementation predates Git and is not represented as fabricated incremental commits. `.gitattributes` keeps source checkout line endings at LF while preserving the supplied CSV bytes. Local credentials and runtime files remain ignored.

The supplied handoff's `local-runtime/submission-git/` contains a source ZIP, a self-contained `enrolment-sync.bundle` with local history, SHA-256 sidecars, and source/provenance manifests. A source ZIP does not contain `.git`. To review the history offline:

```sh
git clone /path/to/enrolment-sync.bundle enrolment-sync
cd enrolment-sync
git log --oneline
```

Then follow the Docker setup above. The private origin is configured; external reviewer access awaits the reviewer username.

## Optional MCP server

The server implements the [MCP stdio transport](https://modelcontextprotocol.io/specification/2025-06-18/basic/transports), [lifecycle](https://modelcontextprotocol.io/specification/2025-06-18/basic/lifecycle), and [tools](https://modelcontextprotocol.io/specification/2025-06-18/server/tools) contracts for protocol version `2025-06-18`. Start the Compose stack first so its database/schema are ready, then use an interactive client process without allocating a TTY:

```sh
docker compose exec -T api php bin/mcp-server
```

Example MCP client configuration (replace the project path with your checkout):

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "--project-directory", "/absolute/path/enrolment-sync", "exec", "-T", "api", "php", "bin/mcp-server"]
    }
  }
}
```

After `initialize` and `notifications/initialized`, discover the tools with `tools/list`:

| Tool | Arguments | Effect |
| --- | --- | --- |
| `preview_import` | `file_path` | Read-only PostgreSQL preview; returns summary, first 25 rows with changes, token, file hash, revision, and expiry |
| `apply_import` | `file_path`, `preview_token` | Applies the exact previewed file atomically; returns result summary and idempotent retry status |

Paths refer to the server filesystem: for the supplied sample use `/app/sample/enrolments_sample.csv`. Inspect the preview and obtain operator approval before calling apply. The token is opaque, contains a random preview identifier/capability, and is verified against a server-held hash. It binds the canonical original path, file contents, immutable snapshot, expiry, and database revision. Missing/bogus/tampered/expired tokens, another file (even identical bytes at another path), changed files, and DB drift are rejected. The original file and snapshot must remain available. Reusing an already-applied valid token retries safely without another enrolment mutation.

This is a trusted local subprocess with the launcher's file/database permissions; there is no network MCP listener or remote authentication layer. Do not expose it to untrusted clients or pass tokens into logs. JSON-RPC stdout contains only newline-delimited messages; diagnostics go to stderr. Requests are capped at 64 KiB. Tool failures use `isError`; malformed messages/arguments use JSON-RPC errors. Workspaces default to `storage/mcp-previews`, are ignored by Git, and expire with `PREVIEW_TTL_SECONDS`; `MCP_PREVIEW_STORAGE` can override the directory when passed into the server process. Tests cover protocol recovery, bounded framing, read-only preview, restart/retry, token/file/expiry/drift refusal, busy locks, malformed files, and CLI tuple parity.

## Configuration

See `.env.example` for all settings. `DATABASE_URL`, if present, takes precedence over `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD`. `DB_HOST_PORT` controls the host mapping only; the API connects to PostgreSQL on container port 5432. `DB_TEST_NAME` must differ from `DB_NAME`. `API_PORT` and `WEB_PORT` default to 8080 and 5173. `VITE_API_PROXY_TARGET` defaults to `http://api:8080` inside Compose.

| Variable | Local default | Purpose |
| --- | --- | --- |
| `DB_HOST`, `DB_PORT` | `db`, `5432` | API-to-PostgreSQL address inside Compose |
| `DB_NAME`, `DB_USER`, `DB_PASSWORD` | `sync` | Disposable local development database credentials; replace for other environments |
| `DB_HOST_PORT` | `5432` | Host mapping; use another free port when occupied |
| `DB_TEST_NAME` | `sync_test` | Isolated disposable integration-test database |
| `DATABASE_URL` | unset | Optional PostgreSQL DSN overriding individual connection fields |
| `API_PORT`, `WEB_PORT` | `8080`, `5173` | Host ports for API and web |
| `VITE_API_PROXY_TARGET` | `http://api:8080` | Vite's server-side API proxy destination |
| `VITE_API_BASE_URL` | empty | Browser API prefix; empty uses the same-origin proxy |
| `VITE_USE_POLLING` | `true` | Detect Windows/WSL bind-mount edits |
| `PREVIEW_TTL_SECONDS` | `7200` | Preview retention; cleanup uses a 60-second minimum |
| `APP_SECRET` | development placeholder | Reserved; not used to sign preview tokens |

`PREVIEW_TTL_SECONDS` controls preview retention. Apply uses an opaque cryptographically random token whose hash is stored alongside the immutable file hash and database revision; `APP_SECRET` is reserved and not used for custom token signing. `VITE_USE_POLLING=true` enables reliable file watching for Windows source mounted into WSL; set it to false on native Linux if polling is unnecessary. See the [Vite WSL watcher notes](https://vite.dev/config/server-options#server-watch). PHP uses UTC and a 128M default memory limit. Input dates use Pacific/Auckland; ambiguous autumn times choose the earlier instant, and nonexistent spring times are rejected. Input supports UTF-8, optional BOM, LF/CRLF, quoted multiline fields, and up to six fractional-second digits. Records are capped at 1 MiB and 256 columns. Trailing blank records are ignored; interior blank records are invalid data records.

## Code ownership

- `src/Config/`: environment-derived connection settings.
- `src/Database/`, `sql/schema.sql`: PostgreSQL connections and schema installation.
- `src/Cli/`, `bin/sync`: CLI arguments, streaming stdout, and exit codes.
- `src/Core/Csv/`: strict streaming CSV parsing and logical record numbering.
- `src/Core/Normalisation/`, `src/Core/Validation/`: shared field policy and timezone conversion.
- `src/Core/Index/`, `src/Core/Classification/`: temporary SQLite storage and whole-file conflict resolution.
- `src/Core/ImportService.php`, `src/Core/Diff/`: read-only snapshots, atomic writer locking, database reconciliation, and retries.
- `src/Core/Export/`, `src/Http/`, `public/index.php`: rejects streaming, HTTP upload, tokens, pagination, and preview retention.
- `web/src/`: frontend presentation.

Callers of `IntraFileClassifier::classify()` own the returned workspace and must call `close()` in `finally`. Invalid records never participate in intra-file duplicate/stale/role-conflict checks. The file-only classifier opens no PostgreSQL connection. `ImportService` owns database diffing and transaction boundaries. API workspaces are explicitly retained for later requests and removed on expiry. All app writes must use the canonical import service/lock; manual database writes that bypass revision updates are outside the preview-consistency guarantee.

The data model uses `enrolments` keyed by normalised email/course, a singleton `sync_state` revision for preview drift detection, and `import_runs` for API retry history. CLI and HTTP delegate to the same `ImportService`; React displays the server's classifications rather than reimplementing the rules. SQLite workspaces bound PHP memory while preserving complete-file decisions and paginated results.

See `DECISIONS.md` for policies and `AI_USAGE.md` for AI contributions and corrections. Planning and implementation history live outside this submission directory in `../planning/` in the supplied handoff.
