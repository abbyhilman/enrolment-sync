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

A local Git baseline, independent clone-based reviewer rehearsal, and source-package audit have passed. The repository is publicly accessible at [abbyhilman/enrolment-sync](https://github.com/abbyhilman/enrolment-sync); reviewers can browse or clone it without an invitation.

## Import flow

```mermaid
flowchart TD
    Upload[Upload CSV or try the sample] --> Parse[Parse, normalize and validate each record]
    Parse --> FileChecks[Resolve whole-file duplicates and role conflicts]
    Parse -->|Malformed file| Fix[Fix the CSV and upload again]
    Fix --> Upload
    FileChecks --> Diff[Compare candidates with PostgreSQL in a read-only snapshot]
    Diff --> Review[Review counts, filter rows and inspect field changes]
    Review --> Rejects[Download rejects.csv for skipped and conflicting rows]
    Review --> Apply[Choose Apply]
    Apply --> Guard{Token, expiry, file and database revision valid?}
    Guard -->|Refresh required| Upload
    Guard -->|Valid| Write[Atomically upsert eligible create and update records]
    Write --> Result[Show saved results and retain apply history]
    Result --> Rejects
```

This follows the React UI's retained-preview workflow. HTTP and optional MCP delegate to the same `ImportService`; the CLI uses the same rules, with direct imports comparing fresh database state under the writer lock. Preview does not write PostgreSQL, but uses a temporary SQLite workspace. Apply checks the retained context under the appropriate locks and commits enrolments/history together; retrying the same valid applied preview returns the recorded result. Filters only change inspection, and existing enrolments absent from the CSV are kept under the documented non-destructive policy.

## React UI walkthrough

![Enrolment Sync tutorial: sample upload, preview, record details, filters, apply and the rejects download action](docs/assets/ui-walkthrough.gif)

The looping GIF uses the supplied sample in a separate local demo database:

1. Choose a CSV or click **Try sample CSV**.
2. Review the summary, open **View details**, and filter records that need attention.
3. Clear filters and click **Apply 32 changes** for the sample on an empty database.
4. Check the result and use **Download rejects** to fix the four skipped/conflicting records.

The sample has 36 records: 32 eligible creates, 2 skipped records and 2 conflicts. Reimporting it produces 32 unchanged records and the same rejects. The GIF is a captioned sequence captured from the running React UI; its pauses are edited for readability.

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

The latest rehearsal used a fresh HTTPS clone of the private GitHub repository at `36a9a13f0af497102d33ad2d9c9d0320c9bd3561`, with fresh database/dependency volumes. It passed Composer validation, PHPCS, PHPStan level 8, **91 PHPUnit tests / 739 assertions**, the 5,000-row/32M smoke, TypeScript, **13 Vitest tests**, and Vite build. Coverage includes real HTTP uploads, CLI/API/MCP parity, rollback injection, five rounds of two concurrent CLI writers, preview capability/refusal/retry checks, formula-safe CSV, TTL cleanup, and UI pending/retry states. Assertion counts can vary with concurrency polling. Exact output is retained in the supplied handoff's `../../local-runtime/qa-remote-rehearsal.log`; earlier runs remain historical evidence. Session 9 UI polish and its separate native-browser/frontend checks are described below.

A 200,000-record benchmark at PHP `memory_limit=128M` completed both strict JSON dry run and apply; each returned 199,991 creates, 7 skipped records, and 2 distant conflicts. The latest remote-clone run measured **10.624 seconds / 4,194,304 peak PHP bytes** for dry run and **16.958 seconds / 6,291,456 bytes** for apply. Every row/reason and workspace cleanup assertion passed. Output is in `../../local-runtime/qa-remote-rehearsal.log` in the handoff. PHP peak allocation excludes PostgreSQL and OS/native-process memory; timings are evidence for this environment and fixture.

On 15 December 2026, native Brave visual QA exercised the full desktop window and DevTools responsive widths of 320, 390, 768, and 1024 px. Upload, sample preview, action/reason filters, search/empty results, pagination, scrolling details, Escape/focus restoration, invalid/empty-file recovery, apply, unchanged reimport, and a completed rejects download passed in a disposable database. The workflow fills the page; narrow tables scroll locally and mobile dialogs use one column. Small corrections add 44px mobile controls, singular record labels, and a served/built SVG favicon. All 13 UI tests and strict TypeScript/Vite build passed again. The earlier browser-unavailable limitation is superseded by this native run; touch hardware, virtual keyboards, screen-reader software, and other browser engines remain untested.

Real HTTP checks through the cloned Compose stack's Vite proxy passed upload, counts, action/reason filters, pagination, empty search, rejects CSV/attachment headers, wrong-token refusal, apply, idempotent retry, and unchanged reimport. A controlled stop/start of only the disposable reviewer DB produced a generic HTTP 503, recovered to 200, and preserved its counts/revision/history. Evidence: `../../local-runtime/qa-http.log` and `qa-recovery.log`. Main development counts/revision remained unchanged. Reviewer containers/volumes were removed after QA; local environment files, runtime previews, caches, dependencies, planning, and original attachments are excluded from Git and packages.

## Local history and offline review

Git history starts with one honest baseline of the already-implemented application, followed by the clone-verification documentation change. Earlier implementation predates Git and is not represented as fabricated incremental commits. `.gitattributes` keeps source checkout line endings at LF while preserving the supplied CSV bytes. Local credentials and runtime files remain ignored.

The supplied handoff's `local-runtime/submission-ready/` contains the submission source ZIP, a self-contained `enrolment-sync.bundle`, SHA-256 checksums, and source/provenance manifests. Earlier packages are historical evidence. The operator's final gate list lives outside the application repository in `../planning/SUBMISSION_CHECKLIST.md`. A source ZIP does not contain `.git`. To review the history offline:

```sh
git clone /path/to/enrolment-sync.bundle enrolment-sync
cd enrolment-sync
git log --oneline
```

Then follow the Docker setup above. The public GitHub repository can also be cloned directly without a reviewer invitation.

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
