Ты reviewer E17-repair-2 (не исполнитель) в /home/vostrikov/projects/edufy.
Роль: Composer 2.5 · default (назначение stages.json: E17 review_model).
cwd: /home/vostrikov/projects/edufy. Ветка: feat/edufy-core.

Это review-only: продукт, тесты, миграции, guard, PHPStan baseline **не менять**. Не stash / reset / checkout / delete чужого dirty. Не коммитить. Не ставить E17 VERIFIED, пока оба шага FINAL-VERIFICATION не PASS на этом snapshot (Grok review-only + этот Composer review) и hosted CI честно NOT_RUN без PR.

Не доверяй отчётам исполнителя вслепую: перечитай код, SQL, логи и hashes. Evidence — утверждения для проверки.

СНАЧАЛА прочитай:
  audits/2026-09-19-execution/RUNBOOK.md
  audits/2026-09-19-execution/FINAL-VERIFICATION.md
  audits/2026-09-19-execution/progress.md
  audits/2026-09-19-execution/CONTINUATION.md
  audits/2026-09-19-execution/evidence/E17.md          (не переписывать)
  audits/2026-09-19-execution/evidence/E17-review.md   (не переписывать)
  audits/2026-09-19-execution/evidence/E17-repair.md
  audits/2026-09-19-execution/evidence/E17-repair-2.md
  Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php

Snapshot (сверить git rev-parse / status, не верить строке):
  HEAD 8f2ac44c698fda429e30b03eabecdfc3164f9f31
  Product producer 8af4a433d8dc184d9deaf2128570882c71b85e85
  Dirty: P16.12 (ports/MODULE_MAP/AST/detectors) + E17-repair + E17-repair-2. Чужой P16.12 не «чинить» в review.

Утверждения исполнителя (проверить по логам, не копировать как истину):

  Feature `--testsuite=Feature`
    EXIT 0; 0 failed / 1 risky / 1347 passed (5273); 740.42s; seed 1789933750
    лог: audits/2026-09-19-execution/evidence/E17-repair-2/suite-feature.txt
    было: 47 failed / 1300 passed, seed 1789928141

  F-matrix (71 path, E17/f-matrix-files.txt)
    0 failed / 1 risky / 471 passed (1830); 122.98s; seed 1789935290
    лог: audits/2026-09-19-execution/evidence/E17-repair-2/f-matrix.txt

  Risky оба раза: SourceContractsTest «it derives ai_credit…» no assertions — claimed E11 baseline, не Major.

  Deptrac JSON: Violations 0 / Uncovered 0 / Allowed 5739
    audits/2026-09-19-execution/evidence/E17-repair-2/deptrac.json
    (было allowed 5736 — сверить, не считать автоматом регрессией)

  Pint `--test` RUNBOOK: **не 0**. remaining: tests/Feature/Timetable/TimetableWriterTest.php
    audits/2026-09-19-execution/evidence/E17-repair-2/pint.json

  PHPStan max: **3 errors** (регрессия относительно E17-repair `[OK] No errors`):
    FileErasureHandler.php:32 argument.type array_unique
    DigestJob.php:104 binaryOp.invalid mixed . '|'
    NotificationErasureHandler.php:52 binaryOp.invalid mixed . '|'
    лог: audits/2026-09-19-execution/evidence/E17-repair-2/phpstan.txt

  Unit `--testsuite=Unit` и Arch `--testsuite=Arch` в repair-2 **не перегонялись** (held E17-repair: Unit 27 / Arch 70).
  plan-lint `--gate all` на момент handoff мог ещё идти — смотри E17-repair-2/plan-lint-gate-all.txt, не выдумывай 0 ERROR.

ЖЁСТКИЕ ЗАПРЕТЫ:
  - Не ослаблять и не «улучшать» TenantSqlGuard в этой сессии.
  - Не PHPStan baseline / table-ownership silencing.
  - Не помечать P9.2 / P13.3 Done.
  - Не переписывать evidence E00–E16 и E17.md / E17-review.md. Новый файл: evidence/E17-repair-2-review.md
  - Hosted CI = NOT_RUN (нет PR). F11 concurrency в этой сессии не обязателен, если не трогал clubs capacity; если перегоняешь — exclusive edufy_test.

ЧТО ПРОВЕРИТЬ (корни, не зелёные точки):

1. TenantSqlGuard всё ещё `\b(or|union|with)\b|--|/*/'` без blanket allowlist. Школьный SQL repair: conjunctive / bound `?` / `?::jsonb`, не quotes. Detectors/hold-readers: DB::table, не Eloquent platform `school_id IS NULL`.
2. ClubVetting: fail-closed Moderation adapters (P7.2 default false) vs «Forbidden succeeded»; не leftover TX mask.
3. Schema down() без CASCADE: org_ministries_region_id_foreign перед drop org_regions; digest FK перед drop ai_recommendations/summaries; входящие FK на ai_tasks (mod/msg/soc/cnt/vid).
4. AiTask delete в schema-тесте — PDO, write-guard named-edge не ослаблен.
5. MembershipWritePath snapshot совпадает с ClubMembershipWriter (stringField), writer не подгоняли под тест.
6. Platform minimum: PDO jsonb inject + flush `cache.store` (не путать с Cache::flush() после config array).
7. Не принять Feature 0 failed как Q02 PASS при Pint remaining + PHPStan 3 на файлах erasure/digest.

КАК РАБОТАТЬ:
  1) Isolation: docker compose ps; pg_isready; exclusive edufy_test=0; migrate:status через scripts/run-test-artisan.php. PHP в app-контейнере.
  2) Независимый rerun минимум: Arch `--testsuite=Arch`; точечно 1–2 спорных Feature-файла; сверка Pint/PHPStan/Deptrac с логами (команды RUNBOOK, docker compose exec -T app, test-artisan **без** голого `--`).
  3) Полный Feature заново не обязателен, если лог 1789933750 читается и HEAD/dirty совпадают; если snapshot разъехался — не held.
  4) Verdict в E17-repair-2-review.md: PASS/FAIL review утверждений + acceptance E17 (скорее всего всё ещё IN_PROGRESS: Q02 не зелёный, CI NOT_RUN, нет второго Grok review-only если его не было).

DoD review:
  - evidence/E17-repair-2-review.md с командами, exit, counts, seed
  - Явно: что confirmed / что held / что регрессия (Pint/PHPStan)
  - progress.md: E17 остаётся IN_PROGRESS, пока Q02/CI/оба review не закрыты; REOPENED owners не снимать автоматом
  - Hosted CI NOT_RUN; не коммитить
