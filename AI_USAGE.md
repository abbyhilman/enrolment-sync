# AI usage

Last updated: 2026-12-14. The candidate remains responsible for understanding, explaining, and changing the submitted code.

## Contributions

The inherited handoff attributes planning and the initial Docker/configuration/health-check/test scaffolding (T01–T02) to earlier AI-assisted sessions. The current session independently inspected the source, original starter archive, and brief, prepared Docker Engine/Compose inside this laptop's existing WSL Ubuntu, and implemented T03–T06: schema installation, CLI dispatch, streaming CSV parsing, normalisation/validation, deterministic Auckland time conversion, temporary SQLite storage, and whole-file classification tests.

AI also identified a planning defect: ignoring a newer source timestamp when the payload is identical loses the latest observed version. The PRD and task plan now require a timestamp-only update and a real-database regression test in T07/T09, now implemented and passing.

## Actual corrections in this session

- **Unnecessary PHPStan branch:** AI initially checked whether `DateTimeZone::getTransitions()` returned false even for the fixed named Auckland timezone. PHPStan level 8 reported `identical.alwaysFalse`. Removing that redundant branch preserved DST tests and passed analysis.
- **PowerShell argument handling:** The first local helper treated the single `ps` argument as a scalar. Running it produced `unknown docker command: "compose p"`. A typed string array corrected argument forwarding; the subsequent status command listed all three running services successfully.
- **Incomplete initial validation:** `composer validate --strict` identified missing package license metadata, and PHPCS reported lines longer than 120 characters. Metadata and formatting were corrected rather than weakening the checks. Docker's first image pull also encountered a real network timeout; a subsequent pull completed. These are execution/setup issues, not evidence of successful product behavior before verification.

## Session 4 contributions and observed corrections

AI implemented T07–T15: database diff/apply, strict streaming CLI, real two-process concurrency checks, HTTP upload/preview/filter/apply/rejects, opaque preview tokens and retries, TTL cleanup, responsive React UI, workflow tests, and a 200k benchmark harness. The UI was authored directly from the operator task; no confidential project source was uploaded to Figma/Stitch or a design-generation service.

Actual corrections:

- The first concurrency test observed `pg_stat_activity` from the transaction holding the lock; its statistics snapshot stayed stale and reported zero waiting writers. A separate autocommit monitoring connection observed the actual wait condition. Five repeated two-process runs then passed, preserving the newest payload.
- The first local browser run still showed the health-only page while current source was visible in the container. The non-polling Vite watcher had not observed Windows-side edits on the WSL bind mount. Enabling configurable polling and loading the new config exposed the new UI; subsequent live edits appeared in the browser.
- A browser automation download-event listener stalled and expired. No browser download completion was claimed from that attempt. Real HTTP tests independently verified the CSV response/contents and download link, and the browser sample preview/filter/apply workflow succeeded.
- PHPCS identified multiline-call formatting and overlong lines; these were fixed with the existing formatter and small formatting edits. React's test runner also exposed an unawaited health-state update in a synchronous invalid-file test; waiting for the observed health result removed the warning.

## Session 5 UI refinement

AI implemented the requested full-width horizontal import progress, grid-based record details modal, and reusable loading skeleton. The work used the existing React/CSS stack without external design assets, additional dependencies, or backend changes. Three additional UI tests cover dialog focus/scroll restoration and deferred preview/record loading; existing workflows were adapted to the modal.

TypeScript initially identified two obsolete `phase === 'uploading'` comparisons after upload rendering moved into its own skeleton branch. Removing those unreachable branches corrected the build. Final verification passed all 11 UI tests and the TypeScript/Vite build, recorded in `../../local-runtime/ui-verification.log`.

Live browser checks at 1600/390/320 px confirmed the full-width workflow, one-column mobile modal, internal dialog scrolling, no document overflow, keyboard containment, Escape/focus restoration, and visible preview skeleton. Native focus behavior was checked in the browser; jsdom's dialog shim is not evidence of browser focus containment. No apply or database reset was performed in this UI refinement.

## Session 6 reviewer rehearsal and UI precision

AI audited the local application package, completed the environment table and architectural summary, removed npm's lockfile-bypassing install fallback, and prepared source snapshots with per-file SHA-256 manifests. Packaging excludes local environment files, dependencies, caches, previews, planning, and original attachments. No source was uploaded externally.

A genuine clean-setup defect was discovered: the earlier passing PHPStan run had benefited from cache, while an uncached parallel run failed at the default 128M limit. The first rehearsal stopped on that failure (`../../local-runtime/rehearsal-initial.log`). Composer now grants PHPStan alone 512M; a second fresh-directory/fresh-volume rehearsal passed the full suite and a 200k import benchmark still explicitly constrained to 128M. The application memory setting was not raised.

The user also requested more precise UI spacing. Browser measurement showed the table already filled its container; automatic column sizing and the below-text detail action created the perceived unused area. AI added fixed column proportions, a right-aligned details button, consistent page gutters, readable table type, balanced mobile summary rows, and a 44px modal close target. Checks at 1600/1024/390/320 px verified alignment, no page overflow, long-email wrapping, and modal focus restoration.

The latest isolated reviewer run passed 83 PHP tests, 11 UI tests, PHPCS, PHPStan, TypeScript, build, schema/dry-run checks, smoke, and the 200k benchmark. Its browser preview/apply saved 32 sample records only in the disposable reviewer database; no console warnings/errors were captured. Evidence: `../../local-runtime/rehearsal.log`. Main development database counts/revision remained unchanged. Final packaging differs from the tested source snapshot only in these English documentation updates; executable/configuration file hashes are compared before delivery.

## Session 7 local Git and clone-based verification

After the user requested continuation of the offered local Git step, AI initialised `main`, staged only the audited 79-file application allowlist, and created baseline `e86ccc82677617fd1e96094e704245176cde003d`. The existing configured Git identity was used. Prior work is represented honestly by that baseline; no earlier commit history or dates were fabricated. Runtime/configuration secrets, dependencies, caches, previews, planning, and original attachments remain outside Git.

AI added `.gitattributes` for LF source checkout while retaining the original CRLF CSV bytes. The initial whitespace check flagged the CSV's carriage returns; a fixture-scoped `whitespace=cr-at-eol` attribute corrected that false positive without rewriting the fixture. Two TypeScript files had line endings normalised before the baseline commit; no application behavior changed.

An independent `git clone --no-hardlinks` matched all 79 audited file hashes. With fresh database/dependency volumes, it passed 83 PHP tests (452 assertions on this run), 11 UI tests, PHPCS, PHPStan, TypeScript/build, schema/sample dry-run/no-write checks, smoke, and the 200k/128M benchmark. Browser sample preview/details/apply saved 32 records only in the disposable reviewer database, with no captured console warnings/errors. Main development counts/revision remained unchanged. Evidence: `../../local-runtime/git-rehearsal.log`. Subsequent application changes are limited to README/DECISIONS/AI_USAGE recording these results, committed separately. Source ZIP and a self-contained Git bundle are prepared locally with checksums; no source upload or remote publication was performed.

## Session 8 Bug Hunter correction

The user requested a full QA pass. Bug Hunter reproduced a React workflow race: typing a search and immediately applying allowed the pending debounce to fetch rows and replace the `applying` phase with `idle` before the apply response arrived. The `busy` ref still prevented a duplicate write, but the UI could display a ready state and enabled controls prematurely. A deterministic fake-clock test failed on the old code (`../../local-runtime/bughunter-before.log`). Search debounce now pauses during upload/apply and resumes after the operation; the regression and all 13 UI tests pass. A separate network-interrupted apply test verifies retry uses the same preview/token. API negative cases were also expanded for invalid filters, pagination, methods, and literal wildcard searching.

The user explicitly authorised creating/pushing the private GitHub repository and continuing all tasks, including the optional MCP implementation. AI created the private origin and pushed the existing history, then implemented `bin/mcp-server`, `ImportToolHandler`, and `StdioMcpServer` over the shared core. Eight real stdio/PostgreSQL integration tests cover read-only preview, durable tokens across restart, idempotent retries, missing/bogus/tampered tokens, other/changed files, snapshot changes, expiry, DB drift, busy locks, CLI parity, malformed files, protocol recovery, and oversized requests. Before the final remote-clone gate, all 91 PHP tests and 13 UI tests passed, along with PHPCS/PHPStan and TypeScript/Vite build.

Actual corrections during this work: PHPCS identified overlong MCP lines; PHPStan identified unchecked `PDO::query()` return values in the new tests; strict TypeScript identified potentially absent mock calls despite a runtime length assertion. Formatting, an explicit query guard, and explicit mock-call presence checks corrected them without weakening analysis. The original PDF was extracted and rendered locally again for the requirement audit. Original attachments and planning/audit material were not uploaded. Reviewer access remains pending because the user has no reviewer username yet.

Final verification used a fresh HTTPS clone of the private repository at `36a9a13`: 91 PHP tests / 739 assertions, 13 UI tests, PHPCS, PHPStan, strict TypeScript, build, schema/dry-run checks, smoke, and the 200k/128M benchmark passed. Real HTTP/proxy checks validated upload/filter/pagination/rejects/apply/retry/reimport. A controlled reviewer DB outage returned a generic 503 and recovered to 200 with counts/revision/history preserved. Main development counts/revision stayed unchanged. The final live-browser attempt reported local browser access unavailable; earlier visual evidence remains historical, and the final UI evidence is component tests plus real HTTP wiring rather than a new visual run. Evidence logs are in the handoff's `local-runtime/qa-remote-rehearsal.log`, `qa-http.log`, and `qa-recovery.log`.

## Session 9 native browser visual QA

On 15 December 2026, AI used Superior UI Audit/Responsive, focused Superior UI corrections, and native Brave control after in-app browser access remained unavailable. Desktop and DevTools widths 320/390/768/1024 px were inspected. Real file selection, sample preview, filters, search/empty results, pagination, modal scrolling, Escape and trigger-focus restoration, invalid-header retry, empty-file validation, apply, and unchanged reimport worked. The browser completed a 906-byte rejects CSV download; its four rejected rows were inspected locally. Only the disposable visual database was written: 32 enrolments, revision 1, two import history entries after the unchanged reimport. The main database remained 32/1/1; the visual stack and volumes were removed.

Observed minor issues were corrected in `web/src/App.tsx`, `web/src/App.css`, `web/index.html`, and `web/public/favicon.svg`: singular record copy, mobile 44px controls, slightly larger narrow-header status text, and a missing favicon that had generated a 404. Native QA verified the singular label and responsive controls; the console no longer showed the favicon error. Expected HTTP 422 responses occurred only for the deliberately malformed CSV. All 13 UI tests and strict TypeScript/Vite build passed; the served and built favicon matched source bytes. Backend code was unchanged, so the earlier PHP/integration/benchmark evidence was retained without rerunning those suites. The temporary QA tab was closed and emulation disabled.

## Verification boundaries

The final check log in `../../local-runtime/verification.log` records PHPUnit, PHPCS, PHPStan, TypeScript, Vitest, Vite build, schema idempotency, smoke, and health results. API integration uses a real isolated HTTP server and `sync_test`; benchmark uses `sync_benchmark`. The final 200k dry-run/apply metrics and cleanup assertions are in `../../local-runtime/benchmark.log`.

Latest visual QA is recorded in Session 9 above; Session 8 retains full backend and remote-clone evidence. Actual touch hardware, mobile keyboards, screen-reader software, and other browser engines were not tested. Private GitHub hosting/push, real remote-clone QA, and the optional MCP implementation are complete. Reviewer access awaits a username; no collaborator invitation or external submission message was sent. Later UI polish was tested separately from the earlier remote-clone baseline.
