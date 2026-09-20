# E05a — independent model review

## Reviewer identity

- **Model / effort (observed):** Grok 4.6 (Cursor Agent subagent); high effort for this session.
- **Mode:** read-only product code; single writable artifact: this file.
- **Executor claims in `evidence/E05a.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — 545 lines `git status --short` (same HEAD as audit baseline; not a clean commit) |
| Hashed E05a paths | **untracked** (absent from HEAD; present in the worktree) |
| `evidence/E05a/hashes.txt` | **3/3 match** — `sha256sum -c` equals recorded digests |
| `NamedStateMachine.php` | **not in E05a hashes**; dirty vs HEAD (`DB::transaction` → `$this->transactional()` join + Action composition allowlist). Subject `lockForUpdate()` at `fire()` is unchanged |

Hashes verified:

```
fbe0f78b3956829e4e7c3a33cb8fb2d30221cedf5dda320f523c4c32479b6fe2  Modules/Clubs/src/Domain/Fsm/Guards/ClubMembershipGuard.php
026222b900cde2ebc6ee71315a588564ff3af966ff9b076bfe04741608f6c297  tests/Feature/Clubs/Membership/ClubMembershipProcessTest.php
45a3d7a92a171fa0b5c01b1755065a28c26998586c69b33a47337c38660f064e  tests/Feature/Clubs/Membership/concurrency.php
```

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/stages/E05a.md`, `RUNBOOK.md`, `evidence/E05a.md`, `evidence/E05a/hashes.txt`
- `audits/2026-09-19-edufy-audit.md` — F11
- `Modules/Clubs/src/Domain/Fsm/Guards/ClubMembershipGuard.php`
- `Modules/Clubs/src/Domain/Fsm/ClubMembershipMachine.php`
- `Modules/Clubs/src/Application/Membership/ClubMembershipWriter.php`
- `Modules/Clubs/src/Application/Membership/ClubMembershipWriteGuard.php`
- `Modules/Platform/src/Infrastructure/StateMachine/NamedStateMachine.php` (lock at `fire`)
- `Modules/Clubs/src/Domain/Models/Club.php`, `ClubMember.php`
- `Modules/Platform/src/Domain/Models/BelongsToSchool.php`, `BelongsToSchoolScope.php`
- `Modules/Clubs/src/Application/Materialization/MaterializeClubSessionsJob.php` (club lock, no member `FOR UPDATE`)
- `Modules/Clubs/src/Application/Sessions/CreateAdHocSession.php` (club lock first)
- `tests/Feature/Clubs/Membership/concurrency.php`
- `tests/Feature/Clubs/Membership/ClubMembershipProcessTest.php`
- `Modules/Clubs/tests/Invariants/Inv85MembershipCloseOpenTest.php`
- `Modules/Clubs/tests/Invariants/Inv86ParentGateTest.php`
- Spot-check: `tests/Feature/Clubs/Vetting/ClubVettingConcurrencyTest.php` (staff unique / source-row, not capacity)

## Acceptance verification (code)

### F11 — two activations cannot take the last seat

| Requirement | Code behavior | Test coverage |
|---|---|---|
| Shared serialization on **Club**, not different member rows | `NamedStateMachine::fire()` still locks the **ClubMember** subject. `ClubMembershipGuard::activate()` then `Club::query()->whereKey($clubId)->lockForUpdate()->first()` **before** `COUNT(active) >= capacity`. Capacity does not `lockForUpdate` member rows. | `concurrency.php`: two `proc_open` PHP processes, two pending children, `capacity=1` → exactly one `activated`, one `rejected` (`Guard отклонил переход.`), `active=1`, `pending=1` |
| Lock order | Member row (FSM) → club row (guard) → COUNT → status write, all inside the same FSM transaction (`fire()` `transactional()`). Second activate waits on the **club** lock and sees the committed active count (PG `READ COMMITTED`). | Two-connection harness, not sequential `RefreshDatabase` |
| Unique `(club_id, student_id)` is not the capacity constraint | Inv85 still rejects a second **open** row for the same pair. Different students are different rows; unique does not cap occupancy. | Inv85 remains green; concurrency uses two students |
| Closed club | After club lock: `!$club->is_active` → guard false. Request path still refuses inactive clubs without that lock (creation). | `rejects activation when the club is closed` (factory pending + activate) |
| Idempotent retry | `club.activate` `from: ['pending']`. Second `activate()` on an already `active` row fails the edge before the capacity predicate; no second active row. | `rejects a second activate on an already active membership without duplicating enrollment` |
| Retry after a seat frees | Leave does not take the club lock; the next activate does. Sequential: full → leave → activate succeeds, `active=1`. | `allows a pending retry after capacity frees when an active member leaves` |
| Vetting concurrency is not capacity proof | `ClubVettingConcurrencyTest` races staff insert / source revoke-reuse (`23505` duplicate), not last-seat occupancy. | **Not used** as F11 acceptance (correct) |

Single write path for activate: `ClubMembershipService` → `ClubMembershipWriter::activate` → `club.activate`. Direct `StateMachinePort::fire` is rejected (`invokedByMembershipService`). `transitionAction('activate')` only writes `joined_at`; status is `NamedStateMachine::writeStatus`.

`ClubVettingConcurrencyTest` remains a worker-pattern sample, not last-seat proof.

## Lock boundary (review focus)

```
fire(club.activate):
  lock ClubMember (subject)          // FSM; different children ⇒ different rows
  guard.activate:
    lock Club (owner of capacity)    // shared
    if !is_active → deny
    if capacity !== null && COUNT(active) >= capacity → deny
  action + writeStatus(pending→active)
  commit → both locks released
```

This is the correct boundary for F11: the capacity predicate runs under the **club** row lock, not under two member-row locks. Leaving `NamedStateMachine` generic (no club lock inside `fire()`) matches the rejected alternative in `E05a.md`.

Dirty `NamedStateMachine` vs HEAD does not move the lock: it only joins an outer transaction instead of always opening a new one, and widens machine composition. On PostgreSQL, `FOR UPDATE` still lasts until the outermost commit. Not scored as an E05a product change.

Other club-lock consumers (`MaterializeClubSessionsJob`, `CreateAdHocSession`) take the **club** lock first and then **read** members without `FOR UPDATE`. Concurrent activate waits on the club row; that is queueing, not a demonstrated deadlock. Leave/remove/close_by_process change occupancy **without** the club lock; they can only free a seat, not over-admit.

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"` | accepting connections, exit **0** |
| compose services | `app` / `pgsql` / `redis` healthy; **no** queue/scheduler |
| `run-test-artisan.php tinker` `app()->environment()` | `testing` |
| `current_database()` | `edufy_test` (matches `^[a-z0-9_]+_test$`) |
| `filesystems.default` / testing root | `testing` / `/var/www/html/storage/framework/testing` |
| `cache` / `session` / `queue` | `array` / `array` / `sync` |
| `bootstrap/cache/config.php` | absent |
| `migrate:status` Pending | **0** (all Ran) |
| Other `pg_stat_activity` on `edufy_test` | **0** before target suite and again before concurrency |

Preflight **PASS** — DB tests allowed. `migrate:fresh` **not** run.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| HEAD | `git rev-parse HEAD` | **0** | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Hashes | `sha256sum -c evidence/E05a/hashes.txt` | **0** | 3/3 match |
| Isolation | `pg_isready`; `run-test-artisan.php` tinker env/db/fs (+ cache/session/queue); `pg_stat_activity` | **0** | testing / `edufy_test` / testing; 0 foreign sessions |
| Target suite (card E05a) | `docker compose exec -T app php scripts/test-artisan.php --compact --no-tia tests/Feature/Clubs/Membership/ClubMembershipProcessTest.php Modules/Clubs/tests/Invariants/Inv85MembershipCloseOpenTest.php Modules/Clubs/tests/Invariants/Inv86ParentGateTest.php` | **1** | **12 passed**, 38 assertions, seed **1789836252** |
| Same suite, no compact (inner) | `php scripts/test-artisan.php --no-tia` (same three paths) | **1** | **12 passed**, 38 assertions, seed **1789836293** |
| Warning probe | `php -d error_reporting=-1` include `ClubMembershipProcessTest.php` | n/a (fatal on `uses()`) | PHP Warning: non-compound `use DateTimeImmutable` / `use LogicException` / `use Mockery` have no effect (lines 10, 16, 17). `phpunit.xml` `failOnWarning=true` explains Pest exit **1** with all tests green. Same class as E02 (`use Mockery` in `Inv86ParentGateTest.php:11`). |
| Concurrency (isolated DB, separately) | `docker compose exec -T app php tests/Feature/Clubs/Membership/concurrency.php` | **0** | `{"status":"pass","results":[{"status":"activated"},{"status":"rejected","message":"Guard отклонил переход."}]}` |

**Not run (do not treat as PASS):** Pint; PHPStan; Deptrac; full Pest; hosted CI; `ClubVettingConcurrencyTest` as capacity proof.

Executor reported target-suite exit **0**. This review reproduced **12 passed** and process exit **1**. Do not copy the executor exit as verified.

## Findings

No **Major** defect in the F11 lock boundary or last-seat race.

| Sev | Location | Note |
|---|---|---|
| **Minor** | `tests/Feature/Clubs/Membership/ClubMembershipProcessTest.php:10,16,17` | Non-namespaced Pest file: `use DateTimeImmutable`, `use LogicException`, `use Mockery` emit PHP warnings; with `failOnWarning=true` Pest exits **1** after 12 passes. Does not over-admit. Same hygiene E02 already repaired elsewhere. Fix: drop those `use` lines (global names). `Inv86` `use Mockery` is the same class, outside the hashed E05a test file. |
| **Nit** | `tests/Feature/Clubs/Membership/concurrency.php` | Two workers are started before either is joined; there is no in-transaction barrier. A purely sequential schedule could also satisfy 1+1. The harness still uses two real connections and failed closed on this run (`activated` then `rejected`). |
| **Nit** | `ClubMembershipWriter::leave` / `remove` / `closeByProcess` | Occupancy decreases without the club lock. Next activate serializes on Club. Cannot create a second active seat; can reject an activate that raced a leave. Executor already recorded this residual. |

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E05a.md`) | Disposition |
|---|---|
| Activate after `leave` without club lock on the leave path | **Accepted** — serialized by the club lock on the following activate; sequential retry test is green; cannot over-admit |
| Cross-club deadlock with other club-lock consumers (materialize) | **Accepted residual** — materialize/ad-hoc lock Club then read members without `FOR UPDATE`; not demonstrated; PG wait is the documented fallback |
| `ClubVettingConcurrencyTest` not used as F11 proof | **Correct** — staff uniqueness / source-row, not last seat |

## Verdict

**PASS** (F11 fix and lock boundary)

Capacity is serialized on the **Club** row under the activate predicate; FSM still locks only the member subject at `fire()`. Two children competing for the last seat on two PHP processes yield one activation and `active=1`. Closed-club activate and idempotent second activate hold on sequential tests. Vetting concurrency was not treated as capacity evidence.

Target Pest cases are behavior-green (**12 passed**) but the Pest **process** exits **1** because of no-effect `use` warnings — a Minor hygiene issue, not an F11 acceptance miss. Concurrency harness exit **0**. Stage may proceed to owner **VERIFIED** after progress update (reviewer did not modify `progress.md` or product code).

---

```text
Вердикт: approve
Находки:
1. [minor] tests/Feature/Clubs/Membership/ClubMembershipProcessTest.php:10,16,17 — use DateTimeImmutable/LogicException/Mockery в файле без namespace → PHP warning → Pest exit 1 при 12 passed (failOnWarning). Как чинить: удалить эти use.
2. [nit] tests/Feature/Clubs/Membership/concurrency.php — нет барьера внутри транзакции. Как чинить: не обязательно для F11.
3. [nit] leave/remove/close_by_process без club lock. Как чинить: не требуется против переполнения; уже зафиксировано исполнителем.
Прогон инструментов: hashes 3/3 OK; isolation edufy_test exclusive; tests 12 passed seed 1789836252/1789836293 process exit 1; concurrency.php exit 0 (1 activated / 1 rejected); pint NOT_RUN; phpstan NOT_RUN
Не проверено: Pint, PHPStan, Deptrac, full Pest, hosted CI, ClubVettingConcurrencyTest как proof вместимости
```
