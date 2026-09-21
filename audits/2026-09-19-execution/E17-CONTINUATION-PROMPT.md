Ты исполнитель оставшихся Feature-фиксов после E17-repair в /home/vostrikov/projects/edufy.
Модель: Grok 4.6 high. cwd: /home/vostrikov/projects/edufy. Ветка: feat/edufy-core.

Не доверяй отчётам вслепую: перечитай код и SQL. Не stash / reset / checkout / delete чужого dirty.

СНАЧАЛА прочитай:
  audits/2026-09-19-execution/RUNBOOK.md
  audits/2026-09-19-execution/FINAL-VERIFICATION.md
  audits/2026-09-19-execution/progress.md
  audits/2026-09-19-execution/CONTINUATION.md
  audits/2026-09-19-execution/evidence/E17-repair.md
  audits/2026-09-19-execution/evidence/E17.md  (не переписывать; только контекст)
  Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php

Snapshot:
  HEAD 8f2ac44c698fda429e30b03eabecdfc3164f9f31
  Product producer 8af4a433d8dc184d9deaf2128570882c71b85e85
  Dirty: P16.12 (ports/MODULE_MAP/AST/detectors) + E17-repair (query rewrites без OR, NamedStateMachine savepoint, LegalPublicationGate tests, adapter DB::table). Не трогать чужой P16.12, кроме если он сам ломает целевой тест (как Grants grep).

Уже зелёное (не повторять как работу, только регрессия):
  F-matrix 471 passed / 0 failed / 1 risky, seed 1789927841, EXIT 0
  Unit 27, Arch 70, Pint 0, PHPStan 0, Deptrac 0 viol / 0 uncovered / allowed 5736
  plan-lint 0 ERROR / 2 WARN P0
  LegalPublicationGate FatalException снят
  TenantSqlGuard НЕ расширялся (нет blanket allowlist, нет PHPStan baseline)

Последний полный Feature (до дописок quotes/Inv41/Grants): 47 failed / 1 risky / 1300 passed, seed 1789928141, EXIT 2.
Лог: audits/2026-09-19-execution/evidence/E17-repair/suite-feature.txt
После этого прогона УЖЕ дописано, но НЕ перепроверено тестами:
  - NotificationErasureHandler: bound `data <> ?::jsonb`, update data/payload без inline `'{}'`
  - Notify: `whereRaw('data @> ?::jsonb', …)` вместо whereJsonContains
  - EloquentAiTaskCreditScan: DB::table('ai_tasks') без alias `as task`, без Eloquent school_id IS NULL
  - GrantsTest allowlist: DuplicatePlanGrantDetector.php

ЖЁСТКИЕ ЗАПРЕТЫ:
  - Не ослаблять TenantSqlGuard (`\b(or|union|with)\b|--|/*/'`). Не расширять nullableSchoolScopeTables без узкого scoped repository.
  - Не PHPStan table-ownership silencing / baseline suppressions.
  - Не помечать P9.2 или P13.3 Done.
  - Не переписывать старые evidence E00–E16; только новый snapshot (E17-repair-2 или дополнение E17-repair.md).
  - Не коммитить, пока владелец не попросит. Русский Conventional Commit только по просьбе.
  - Не гонять полный Feature первым шагом и не стопорить сессию на 10-минутном AwaitShell. Сначала точечные файлы семейства.
  - Hosted CI честно NOT_RUN, пока нет PR.

КАК РАБОТАТЬ:
  1) Isolation preflight RUNBOOK: docker compose ps; pg_isready; edufy_test exclusive (pg_stat_activity state<>idle = 0); scripts/run-test-artisan.php migrate:status. PHP в app-контейнере.
  2) Тесты: docker compose exec -T app php scripts/test-artisan.php --compact --no-tia -- <paths>
  3) Семья за семьёй: прочитай падение → корень в коде → правка без OR/quotes в школьном SQL → точечный pest → следующая семья. Не открывай 5 семейств сразу.
  4) Platform-детекторы: Query Builder / DB::table, не Eloquent BelongsToSchoolScope (platform даёт school_id IS NULL и прячет школьные строки). withoutGlobalScope запрещён Arch.
  5) Легитимный OR/quotes: переписать конъюнктивными запросами / bound `?` / `?::jsonb`. Идентификаторы в SQL без `'literal'`.
  6) После зелёных точечных семейств — ОДИН полный Feature. Если красный — снова точечно, не крутить suite вхолостую.
  7) Если Feature ≈0 failed: повторить F-matrix + Unit/Arch + static + plan-lint. E17 VERIFIED сам не ставить без Grok review-only + Composer review на том же snapshot. Обновить progress/CONTINUATION/NEXT-SESSION + repair evidence.

ОЧЕРЕДЬ СЕМЕЙСТВ (47 failed, группировка по логу):

A. Уже патчились после suite — ПЕРВЫМИ перепроверить (могут уже быть зелёными):
  tests/Feature/Platform/Erasure/ErasureTest.php
  tests/Feature/Notifications/DurableDeliveryTest.php
  tests/Feature/Billing/Invariants/Inv41_ConsumeInCompletionTransactionTest.php
  tests/Feature/Billing/Grants/GrantsTest.php  (architecture grep)
  tests/Feature/Files/AcademicArchiveLifecycleTest.php
  Если ещё TenantSqlGuard: найди `'` / `\bor\b` / whereJsonContains / `'{}'::jsonb` / Identity\\ в SQL, не трогай guard.

B. TenantSqlGuard / related-school / transfer (E15-семейство):
  CommunicationsLifecycleTest — purged count 1 vs 0 (часто следствие падения erasure).
  SchoolEventsTest / TenantIsolationTest — «Related-school builder requires a RelatedSchoolRecord model»
  Contingent TransitionDetectors — «Transfer requires an explicit school» (platform detector vs StudentTransfer orWhere from/to).
  ClubDetectorsTest — minor_without_approval пустой (detector Eloquent/OR/quotes, см. MinorWithoutParentApprovalDetector).

C. Inv41/Inv0646 (после A):
  Inv41 в логе был 42P01: `"task"."status"` vs `"ai_tasks"` — alias уже убран в EloquentAiTaskCreditScan; если пустой массив — снова platform scope.
  Inv0646SingleConsumePerRunTest — пустой detector list, тот же scan.

D. ClubVetting (известный E13b residual, nested TX / RefreshDatabase):
  tests/Feature/Clubs/Vetting/ClubVettingProcessTest.php — «Forbidden operation unexpectedly succeeded»
  Не маскировать тест. Ищи savepoint / NamedStateMachine / вложенный transaction vs RefreshDatabase leftover, по аналогии с E10.

E. Crisis / Messenger pipes (не LegalPublicationGate):
  CrisisForkTest / CrisisIndependenceTest — AiCrisisEvent count 0; forkFailures empty.
  PrescreenAgeBandTest — ArgumentCountError PrescreenGatePipe::__construct(), 4 passed (тест/DI drift).
  ClubVettingRo* notifications — Mockery ParentRelationshipReader::studentIdsForParent() без expectation.

F. Schema / RefreshDatabase drop (2BP01) — не «починить» дропом каскадом вслепую:
  SettingsMigrationTest — cannot drop org_regions (org_ministries_region_id_foreign)
  AiCoreSchemaTest — cannot drop ai_recommendations (jrn_parent_digest_latest_recomm*); плюс ai-task-write-outside-named-edge
  Пиши зависимость в миграции/drop order или тест-хук проекта, не raw CASCADE на прод-схему.

G. Прочее из 47:
  ContingentFoundationTest TypeError: User expected, string given (~:347)
  TimetableWriterTest ValidationException: «Длительная замена должна начинаться после начала исходной сетки»
  PlatformCoreTest: factories identical arrays + ожидался ValidationException
  MembershipWritePathContractTest: expected `<?php` (snapshot/source contract, возможно dirty P16.12 — не ломай контракт ради теста)
  SourceContractsTest risky без assertion — baseline E11, не чинить как Major

DoD сессии:
  - Точечные семьи A–E зелёные ИЛИ явно задокументированный blocker с owner stage
  - Полный Feature: стремиться к 0 failed; если нет — точный список и причины в evidence
  - F-matrix не сломан (повтор, если трогал journal/billing/messenger/enrollment)
  - progress.md: REOPENED остаются до повторного E17; не ставить VERIFIED самому
  - Hosted CI NOT_RUN; P9.2/P13.3 Not started
