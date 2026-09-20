# E12 — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 (same session, review-with-fix per RUNBOOK); high scrutiny on F19 enforcement boundary.
- **Executor claims in `evidence/E12.md`:** verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| `evidence/E12/hashes.txt` | **3/3** match `sha256sum -c` after pint |
| Platform → Government import | **none** (`grep Government Modules/Platform` empty) |
| `DB::listen` in Government | **removed** |

## Files read

- `audits/2026-09-19-execution/stages/E12.md`, `RUNBOOK.md`, `evidence/E12.md`
- `audits/2026-09-19-structure-second-pass.md` — F19
- `Modules/Government/src/GovernmentServiceProvider.php`
- `Modules/Government/src/Application/Ministry/SchoolJurisdictionWriteGuard.php`
- `Modules/Platform/src/PlatformServiceProvider.php` (beforeExecuting pattern only)
- `tests/Feature/Government/SchoolJurisdictionTest.php`
- `vendor/laravel/framework/.../Connection.php` — `beforeExecuting` runs before `runQueryCallback` (lines ~801+)

## Acceptance verification

| Requirement | Result |
|---|---|
| Enforcement before SQL, not QueryExecuted | **PASS** — `bindSchoolJurisdictionWriteGuard` on `beforeExecuting`; no `DB::listen` |
| Government owns rule; Platform does not import Government | **PASS** |
| New/reconnect connections | **PASS** — `ConnectionEstablished` + eager bind on `DB::connection()` at Government boot |
| Autocommit: forbidden UPDATE leaves `ministry_id`, history, outbox | **PASS** — dedicated Pest case |
| Reconnect still blocks | **PASS** |
| Legitimate transfer atomic + rollback | **PASS** — existing tests green (5/5) |
| Isolation preflight `edufy_test` | **PASS** |

## Commands re-run (reviewer)

| Command | Exit | Notes |
|---|---|---|
| `php scripts/test-artisan.php --compact tests/Feature/Government/SchoolJurisdictionTest.php` | **0** | 5 passed, 19 assertions |

## Reviewer edits

- Host `pint` on scoped files (container FS not writable for pint).
- `GovernmentServiceProvider`: added eager `bindSchoolJurisdictionWriteGuard(DB::connection())` when first failure showed guard not attached to pre-boot connection.
- Test: tenant context + history/outbox counts inside `runForSchool` for autocommit case.

## Verdict

**PASS** — F19 closed for declared acceptance; stage **VERIFIED**.
