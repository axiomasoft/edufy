# E02 — independent model review

## Reviewer identity

- **Model / effort (observed):** Composer 2.5 (Cursor Agent subagent `laravel-reviewer`); default effort for this session.
- **Mode:** read-only product code; single writable artifact: this file.
- **Executor claims in `evidence/E02.md`:** treated as assertions; verified independently below.

## Snapshot

| Item | Value |
|---|---|
| `git rev-parse HEAD` | `2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24` |
| Worktree | **dirty** — 535 lines `git status --short` (same HEAD as E01; not a clean commit) |
| `evidence/E02/hashes.txt` | **20/20 match** — `sha256sum` on every listed path equals recorded digest |

## Files read (product + tests + gates)

- `audits/2026-09-19-execution/stages/E02.md`, `RUNBOOK.md`, `evidence/E02.md`, `evidence/E02/hashes.txt`, `templates/stage-result.md`
- `audits/2026-09-19-edufy-audit.md` — F01, F08 sections
- `Modules/Messenger/src/Application/Gate/MessengerGate.php`
- `Modules/Messenger/src/Infrastructure/Chatom/Pipes/PrescreenGatePipe.php`
- `Modules/Moderation/src/Application/Prescreen/PrescreenAdapter.php`
- `Modules/Identity/src/Contracts/AgeBand.php`, `StudentAgeReader.php`
- `Modules/Identity/src/Infrastructure/StudentAgeReader.php`
- `Modules/SchoolOrg/src/Contracts/ClassTeachingReader.php`
- `Modules/SchoolOrg/src/Infrastructure/ClassTeachingEloquentReader.php`
- `Modules/Clubs/src/Contracts/ClubMembershipReader.php`
- `Modules/Clubs/src/Infrastructure/ClubMembershipEloquentReader.php`
- `Modules/Social/src/Application/Resolvers/ActorResolver.php`
- `deptrac.yaml` (Messenger `ruleset` line)
- `docs/03_Dev/design/19_MODULE_MAP.md` (Messenger `depends_on` + registry JSON)
- `tests/Feature/Messenger/MessengerGateTest.php`, `PrescreenAgeBandTest.php`, `support.php`
- `tests/Feature/Moderation/PrescreenMappingTest.php`
- Spot-check: `tests/Feature/Invariants/Communications/Inv27_CrisisIndependenceTest.php`

## Acceptance verification (code)

### F01 — adult↔child relations

| Scenario | Code behavior | Test coverage |
|---|---|---|
| Stranger child + valid foreign `classId` | `actorLinkedToStudentClass`: enrolled check on **target** in given `classId`; foreign class → not enrolled for target in actor’s context → deny `AdultStrangerChild` | `MessengerGateTest` «denies teacher to a stranger child even with a valid foreign classId» |
| Other school / spoofed `schoolId` | `SchoolClassReader` `school_id` must match context `schoolId` | «denies teacher to an enrolled student of another school even if schoolId is spoofed» |
| Club leader without target membership | `isActiveMember` on target + `belongsToSchool` + `canLead` | «denies club_leader when the student belongs to a different club» |
| Real teacher / homeroom / club member | `ClassTeachingReader::teaches` or homeroom class ids; club path with active member | allow tests for teacher, homeroom, club_leader |
| Unknown relation (e.g. admin→minor) | `hasLegitimateAdultChildRelationship` → `false` for roles outside parent/teacher/homeroom/club_leader | implicit via stranger-child tests; adult roles without link denied |
| Safety-path throw | `checkScope` wraps relationship check in `try/catch (Throwable)` → deny, not allow | «denies when a class teaching lookup throws…» |
| Unknown target age (minor floor) | `ageBand()->isMinor()` true for `Unknown`; relationship still required | «denies adult to child when target age is unknown» (mock maps `null` → `AgeBand::Unknown`) |

### F08 — prescreen age_band

| Requirement | Evidence |
|---|---|
| Closed set child/teen/adult/unknown | `Identity\Contracts\AgeBand`; `StudentAgeReader::ageBand()` thresholds &lt;13 / &lt;18 |
| Unknown does not weaken minor floor | `AgeBand::isMinor()` → true for all except `Adult`; gate uses `ageBand()->isMinor()` |
| Reject `13_plus` | `PrescreenAdapter::AGE_BANDS` + validation; tests in `PrescreenMappingTest`, `PrescreenAgeBandTest` |
| Pipe passes canonical band; fail-closed to `unknown` | `senderAgeBand()` try/catch → `AgeBand::Unknown->value` |

### DAG / crisis

- **Deptrac:** `Messenger` layer allows `SchoolOrgContracts` and `ClubsContracts` only (plus existing contract layers); no `SchoolOrg\` / `Clubs\` product imports in `MessengerGate` / `PrescreenGatePipe`.
- **MODULE_MAP:** Messenger `depends_on` includes `SchoolOrg` and `Clubs` (module-level topology), consistent with contract-only code imports.
- **Inv27:** `Inv27_CrisisIndependenceTest` in target suite; crisis path unchanged by E02 scope (independence preserved at test level).

## Isolation preflight (before DB tests)

| Check | Result |
|---|---|
| `run-test-artisan.php tinker` → `current_database()` | `edufy_test` |
| `filesystems.default` | `testing` |
| `cache` / `session` / `queue` | `array` / `array` / `sync` |
| `bootstrap/cache/config.php` | absent (`NO_CONFIG_CACHE`) |
| Other `pg_stat_activity` on current DB | **0** (via Laravel connection) |
| queue/scheduler compose services | not running |
| `pg_isready` | accepting |

Preflight **PASS** — DB tests allowed.

## Commands run (reviewer)

| Check | Command | Exit | Counts / notes |
|---|---|---|---|
| Target suite | `make test ARGS='--compact --no-tia tests/Feature/Messenger/MessengerGateTest.php tests/Feature/Messenger/PrescreenAgeBandTest.php tests/Feature/Messenger/DenyByDefaultTest.php tests/Feature/Messenger/PipelineCompositionTest.php tests/Feature/Moderation/PrescreenMappingTest.php tests/Feature/Invariants/Communications/Inv03_MessengerGatePolicyTest.php tests/Feature/Invariants/Communications/Inv28_MinTargetAgeOnTargetTest.php tests/Feature/Invariants/Communications/Inv30_ParentMembershipLinkTest.php tests/Feature/Invariants/Communications/Inv27_CrisisIndependenceTest.php tests/Arch/ModuleRegistryConsistencyTest.php'` | **0** | **94 passed**, 452 assertions, random seed **1789830716** |
| Pint (E02 product PHP only) | `docker compose exec -T app php vendor/bin/pint --test` on 13 enumerated product paths | **0** | 13 files PASS |
| PHPStan (executor-scoped core) | same 8 paths as `evidence/E02.md` (AgeBand, StudentAgeReader, ClassTeaching*, ClubMembership*, MessengerGate) | **0** | no errors |
| PHPStan (extended incl. Prescreen*) | PrescreenGatePipe + PrescreenAdapter added | **1** | 12 errors — pre-existing typing on `ChannelMeta::$school_id`, `PrescreenAdapter` request offsets; **not** introduced by E02 logic changes; outside executor’s scoped PHPStan claim |

**Not run:** full Pest suite, global deptrac/phpstan, hosted CI (per stage scope).

## Findings

| Sev | Location | Note |
|---|---|---|
| **Nit** | `ClassTeachingEloquentReader` | Uses current `ClassSubject.teacher_id` only; historical teaching not modeled — matches executor residual risk; acceptable for E02 acceptance. |
| **Nit** | `Identity\Contracts\AgeBand` vs `Social\Domain\Enums\AgeBand` | Duplicate enum; `ActorResolver` syncs by string value — acceptable if kept in lockstep (E13a downstream). |
| **Nit** | `PrescreenGatePipe.php` / `PrescreenAdapter.php` | PHPStan findings on unchanged structural typing; not a functional regression for F08 on reviewed snapshot. |

No **Major** or **Minor** defects found for F01/F08 acceptance on this snapshot.

## Executor residual risks — reviewer disposition

| Risk (from `evidence/E02.md`) | Disposition |
|---|---|
| Class teaching = current row only | **Accepted** for E02; document for product backlog if historical teaching matters. |
| No concurrency test on enrollment/club membership | **Accepted** — read-path; not required for this stage gate. |
| ModKit verdict behavior for `unknown` vs `child` | **Accepted** — F08 is input contract; external verdict out of scope. |
| Legacy `isMinor():?bool` null for unknown | **Accepted** — Messenger uses `ageBand()->isMinor()`; Clubs `!== false` fail-closed noted by executor. |

## Verdict

**PASS**

F01 and F08 acceptance criteria hold on code read at hashed snapshot; target tests green with exit **0**. Stage may proceed to owner **VERIFIED** after progress update (reviewer did not modify `progress.md`).

---

```text
Вердикт: approve
Находки:
1. [nit] Modules/SchoolOrg/src/Infrastructure/ClassTeachingEloquentReader.php:12 — только текущее преподавание; история не учитывается. Как чинить: вне E02, отдельная карточка если нужен исторический факт.
2. [nit] Modules/Social/src/Application/Resolvers/ActorResolver.php:49 — второй AgeBand enum. Как чинить: держать value-sync или консолидировать в E13a.
3. [nit] PrescreenGatePipe / PrescreenAdapter — PHPStan debt на старых типах; не блокирует F08 при зелёных контрактных тестах.
Прогон инструментов: phpstan (ok на executor-scope 8 файлов; 12 ошибок на расширенном наборе с Prescreen*), pint (ok 13 файлов), tests (ok 94 passed, exit 0, seed 1789830716)
Не проверено: полный deptrac JSON delta, полный PHPStan baseline, full Pest, hosted CI
```
