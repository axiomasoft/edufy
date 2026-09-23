# E17 final-report — финальная приёмка snapshot

- Итог: **PARTIAL** (hosted CI **BLOCKED** — billing; REOPENED owners не сняты; Feature/F-matrix process **не** green из‑за `failOnRisky`; P9.2 / P13.3 Not started)
- Дата: 2026-09-21T09:10Z (CI handoff); gates refresh 2026-09-21T08:55Z
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31`
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85` (`8af4a43`)
- Dirty: P16.12 ports/MODULE_MAP + E17-repair + clock-fix `EnsureTaskPartitions` **uncommitted**; plan D249 / journal-exceptions; audit evidence
- Исполнитель refresh: Grok 4.6 high. Продукт в этой сессии **не менялся**.
- Isolation: `edufy_test` exclusive **0**, PHP 8.5.8, workers down. Лог: [E17-final/preflight.txt](E17-final/preflight.txt)
- Feature/F-matrix: [E17-repair-3-feature.md](E17-repair-3-feature.md) (Grok+Composer review **PASS**)
- Gates Unit/Arch/static/concurrency: [E17-final.md](E17-final.md)
- Composer [E17-review.md](E17-review.md) относится к **устаревшему** F-matrix FAIL; не использовать его acceptance FAIL как текущие counts. Новый Composer review этого snapshot — следующая сессия.

**VERIFIED запрещён:** hosted CI не зелёный — PR [#13](https://github.com/axiomasoft/edufy/pull/13) @ `8f2ac44`, workflow **Tests** run [35576304149](https://github.com/axiomasoft/edufy/actions/runs/35576304149) **BLOCKED** (billing; jobs не стартовали). Детали: [E17-ci.md](E17-ci.md). Открытые REOPENED не снимать.

P9.2 / P13.3 остаются **Not started**.

Held hashes: TenantSqlGuard `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` (diff **0** vs HEAD и producer); EnsureTaskPartitions `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804`; AiCoreSchemaTest `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2`.

## Feature / F-matrix (текущие counts)

Команда Feature: `php scripts/test-artisan.php --compact --no-tia --testsuite=Feature`. Лог: [E17-repair-3-feature/suite-feature.txt](E17-repair-3-feature/suite-feature.txt).

Команда F-matrix: `php scripts/test-artisan.php --compact --no-tia` + [E17/f-matrix-files.txt](E17/f-matrix-files.txt) (71 path). Лог: [E17-repair-3-feature/f-matrix.txt](E17-repair-3-feature/f-matrix.txt).

| Прогон | Process exit | Failed | Risky | Passed | Assertions | Duration | Seed | Итог |
|---|---:|---:|---:|---:|---:|---:|---:|---|
| Feature | **1** | **0** | 1 | **1348** | 5275 | 718.26s | **1789977934** | **0 failed** |
| F-matrix | **1** | **0** | 1 | **471** | 1830 | 135.55s | **1789979226** | **0 failed** |

Risky: `Tests\Feature\Analytics\SourceContractsTest` без assertion (baseline E11). `phpunit.xml` `failOnRisky=true` → EXIT **1** ≠ test failures. В обоих логах **нет** строк `FAILED`.

Не дважды считать: F-matrix ⊂ Feature. Discovery: Unit **27** + Arch **70** + Feature **1348 passed / 1 risky**. Identity/Contingent/Clubs module tests входят в Feature (`phpunit.xml`).

Блоки 2026-09-20T17:25Z (46 failed) и 2026-09-21T06:31Z (Feature после clock-fix NOT_RUN) ниже — **исторические**. Их FAIL counts **не** текущие.

## F01–F19

Карточные файлы F-matrix **0 failed** (seed **1789979226**). Код перечитан независимо от тех же assertions.

| ID | Итог | Доказательство |
|---|---|---|
| F01 | **PASS** | `MessengerGate`: чужой classId без enrollment / club без `isActiveMember` → deny; cross-school class `schoolId` mismatch → false. `MessengerGateTest` / `DenyByDefaultTest` не в failed. Owner слой E02; grep `ChatomPackage` — не MessengerPort leak |
| F02 | **PASS** | `FinalizeTerm` использует `idsForYear`; посторонний user режется policy. `FinalMarkBoundaryTest` / `FinalizeTermTest` в F-matrix 0 failed |
| F03 | **PASS** | `WebhooksTest` / `WebhookConcurrencyTest` не в failed; эта сессия: WebhookConcurrency в [concurrency-f03-f05-f14-f19.txt](E17-final/concurrency-f03-f05-f14-f19.txt) (8 passed, seed **1789980655**) |
| F04 | **PASS** | `AgentTaskReaderImpl::output()` читает `ai_task_payloads` **без** фильтра `completed`. Homework E2E / Inv41_42 в Feature 0 failed после clock-fix |
| F05 | **PASS** | `entriesAfterCheckpoint` = `seq > last_seq`. LedgerConcurrency в том же pest-прогоне 8 passed |
| F06 | **PASS** | `ParentDigestProjector` берёт artifact через `ParentDigestArtifactReader::forTask`, не reflection probe. `ParentDigestTest` в матрице 0 failed |
| F07 | **PASS** | `ClassChannel` → `edufy_announcement`; member send rejected (`ChatomDriverTest`) |
| F08 | **PASS** | `Identity\Contracts\AgeBand::Unknown` + `isMinor()` = не Adult (minor floor). AgeGate tests в матрице 0 failed |
| F09 | **PASS** | attachments persist/hydrate + held/release в `ChatomDriverTest` |
| F10 | **PASS** | `ShowcaseWriter::submitRequest` идёт в facade `enrollment.request`, не `registerRequest`. `ActivateEnrollmentTest` в Feature 0 failed (TX leftover — repair слой; owner **E10 остаётся REOPENED**) |
| F11 | **PASS** | `Club::lockForUpdate` в `ClubMembershipGuard::activate` до COUNT(active). Two-connection: [f11-after-fresh.log](E17-final/f11-after-fresh.log) JSON `1 activated / 1 rejected`, `F11_EXIT:0` |
| F12 | **PASS** | `ClubAttendancePolicy` date/timezone/`left_at`; attendance tests не в failed |
| F13 | **PASS** | materialization/idempotent tests не в failed |
| F14 | **PASS** | `RejectAiCheck` TX + `lockForUpdate`; HomeworkAiCheckConcurrency в pest 8 passed этой сессии |
| F15 | **PASS** | `exam_weighted` через `EffectiveMarkQuery::effective` leaf (`examNumericValue`). `FinalMarkBoundaryTest` 0 failed |
| F16 | **PASS** | `GenerateScript` требует `isAttested` + реальный `output()`, actor через `RequirePipelineActor`, не `User::factory` в Application |
| F17 | **PASS** | `DispatchGenerationJobs`: любой `! $gate->allowed` → `null` **до** `module.generate`; probe reserve rollback |
| F18 | **PASS** | `Schedule::command('analytics:school-daily')->dailyAt('02:00')->timezone('UTC')->withoutOverlapping()`. Incremental tests не в failed |
| F19 | **PASS** | `beforeExecuting` → `TenantSqlGuard::check` (не after). Autocommit test в `SchoolJurisdictionTest` в pest 8 passed |

Risky: `SourceContractsTest` без assertion (E11) — не маскировать EXIT 1.

## S01–S10, NAMING, Q01–Q03

| ID | Итог | Основание |
|---|---|---|
| S01 | **PASS** | ADR-004 class-role + readonly/DTO явно; Arch **70** seed **1789980351** |
| S02 | **PASS** | Arch `ModuleRegistry` / `SingleWritePath`; не полный rename-audit каждого FQCN |
| S03 | **PASS** | `LegalPublicationGate::isCleared(string $kbEntryId)`; Pest stub в `ModulePublicationTest.php:176` совпадает; Feature 0 failed (исторический FatalException закрыт repair). Government Domain leaks — E13d remaining; Deptrac **0** viol |
| S04 | **PASS** | journal term / identity / crisis owners на месте; wrapper Nit E09b |
| S05 | **PASS** | ContentStudio Lifecycle без `use AiCore\\`; pipeline всё ещё импортирует `AiCore\Domain\Enums\AgentCode` (не lifecycle) |
| S06 | **PASS** (runtime recapture) | Ledger seek = seq; Feature/F-matrix 0 failed после E15/E16 repair. **E15 REOPENED не снят** (owner до закрытия E17) |
| S07 | **PASS** | `ModuleRegistryReader` duplicate/malformed; Arch registry |
| S08 | **PASS** | Platform retention readers; Arch DataLifecycle |
| S09 | **PASS** | Deptrac viol **0** / uncovered **0** / allowed **5752**; MODULE_MAP depends_on в dirty P16.12 |
| S10 | **PASS** | recursive PersonalData — Arch 70, не полный re-walk каждого model |
| NAMING | **PASS** | без blanket rename в этой сессии; Arch зелёный |
| Q01 | **PARTIAL** | PHP ^8.4; path deps в контейнере; clean install held [E17/composer-clean-install.txt](E17/composer-clean-install.txt); PR **#13** → `main` @ `8f2ac44`; hosted **Tests** **BLOCKED** (Actions billing — см. [E17-ci.md](E17-ci.md)); **не** PASS. Uncommitted repair **не** на SHA PR |
| Q02 | **PASS** | Pint remaining **0**; PHPStan `[OK] No errors` после `clear-result-cache`; Deptrac 0/0. PHPStan baseline **нет**. Guard **не** ослаблен. Runtime Feature 0 failed |
| Q03 | **PASS** | plan-lint `--gate all` 0 ERROR / 2 WARN P0 Semantic Next / NEEDS CLARIFICATION. P9.2/P13.3 не Done |

## Обязательные gates

1. Suite discovery: Unit **27** seed **1789980295**; Arch **70** seed **1789980351**; Feature **1348 passed / 1 risky / 0 failed** seed **1789977934**. Identity в Feature.
2. Concurrency: F03/F05/F14/F19 pest **8 passed** seed **1789980655**; F11 two-connection **PASS** после `migrate:fresh` на доказанном `edufy_test`. Первый F11 без схемы — residue DatabaseMigrations, не дефект capacity.
3. Static: Pint remaining 0; PHPStan 0 errors; Deptrac 0/0/5752.
4. Clean composer held same HEAD; hosted CI **BLOCKED** (billing on PR #13) → не VERIFIED.
5. Scaffolder/PSR-4: Arch PASS.
6. Schema: `migrate:fresh` только на `edufy_test` через wrapper для F11 recapture; RefreshDatabase/DatabaseMigrations residual `roles`/`org_clubs` задокументирован.
7. Чужой dirty tree сохранён (`git status --short` **146**); платные вызовы не делались; Guard diff 0.
8. Код F01–F19 перечитан независимо от старых FAIL counts.

## Регрессии → REOPENED (owners **не** снимать)

Исторические owning stages остаются REOPENED до VERIFIED E17 + hosted CI, даже если текущие counts 0 failed:

| Owner | Что было / статус recapture |
|---|---|
| **E15** | TenantSqlGuard `\b(or\|union\|with)\b` ломал школьный SQL — **recapture 0 failed**; правило **не** ослаблено (sha256 held). Owner не снят |
| **E16** | adapter alias/`jrn_marks` + DenyByDefault grep — **recapture 0 failed** (`HomeworkIntegrityScanAdapter` без alias+OR). Owner не снят |
| **E10** | activate leftover TX — Feature 0 failed после repair. Owner не снят |
| **E13c** | LegalPublicationGate stub vs `string` — stub совпадает, Feature 0 failed. Owner не снят |
| **E13a, E13b, E13d, E14a, E14b** | транзитивно REOPENED |

Старые отчёты E10/E13*/E14*/E15/E16 **не** переписывались.

## Minor / принятые риски

- `SourceContractsTest` risky без assertion → Feature/F-matrix EXIT 1
- PHPStan ~4.3s после `clear-result-cache` (`/tmp/phpstan`) — не исторические 196s с тысячами ошибок; `[OK] No errors`
- Pint JSON `time.total=0` при `files: []` (нет remaining) — exit 0
- Deptrac allowed **5752** (E17 исходный 5724; repair-2 5739) — рост allowed, не violations
- Deptrac Government→Identity/Analytics allowed в yaml (E13d remaining)
- AgeGate читает `Identity\Domain\Models\User` (deptrac Messenger→Identity allowed)
- plan-lint 2 WARN P0
- F11 потребовал `migrate:fresh` на `edufy_test` после DatabaseMigrations residue
- Composer `validate` warnings `@dev` azguard

## Next

1. Владелец: GitHub **Billing & plans** → восстановить Actions; **Re-run** [Tests run 35576304149](https://github.com/axiomasoft/edufy/actions/runs/35576304149) на PR #13.
2. Владелец: commit dirty scope (P16.12 + E17-repair + clock-fix) **или** явно принять CI только на `8f2ac44` без uncommitted gates.
3. После зелёного **Tests** на SHA PR: обновить [E17-ci.md](E17-ci.md), Q01 здесь → **PASS** только тогда. E17 остаётся IN_PROGRESS (REOPENED owners).
4. TenantSqlGuard не ослаблять. Не stash/reset.

---

# Архив — 2026-09-21T06:31Z E17-repair-3-handoff (SUPERSEDED)

Полный Feature после clock-fix тогда был **NOT_RUN**. Counts Feature 18 failed (W38) / F-matrix 0 failed seed **1789972129** заменены блоком 2026-09-21T08:55Z выше (Feature seed **1789977934**, F-matrix seed **1789979226**). Текст handoff: см. git history этого файла / [E17-repair-3-handoff.md](E17-repair-3-handoff.md). Не использовать как текущие Feature counts.

---

# Архив — 2026-09-20T17:25Z исходный E17 (SUPERSEDED)

Исторический PARTIAL: F-matrix **46 failed** seed **1789923449**; Feature fatal `LegalPublicationGate` + 129 failed. **Не** текущие counts. Исходный отчёт: [E17.md](E17.md), [E17-review.md](E17-review.md) (Composer PASS review / FAIL acceptance на том дереве). Repair слои E17-repair…E17-repair-3-feature закрыли ту семью на том же HEAD; этот архивный блок оставлен как provenance, не как матрица приёмки.
