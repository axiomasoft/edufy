Ты reviewer E17-repair-3 (не исполнитель) в /home/vostrikov/projects/edufy.
Роль: Composer 2.5 · default (назначение stages.json: E17 review_model).
cwd: /home/vostrikov/projects/edufy. Ветка: feat/edufy-core.

Это review-only: продукт, тесты, миграции, guard, PHPStan baseline **не менять**. Не stash / reset / checkout / delete чужого dirty. Не коммитить. Не ставить E17 VERIFIED, пока оба шага FINAL-VERIFICATION не PASS на этом snapshot (Grok review-only + этот Composer review) и hosted CI честно NOT_RUN без PR.

Не доверяй отчётам исполнителя и Grok вслепую: перечитай код, SQL, логи и hashes. Evidence — утверждения для проверки. Grok review-only уже PASS: не переписывать E17-repair-3-review.md; писать E17-repair-3-composer-review.md.

СНАЧАЛА прочитай:
  audits/2026-09-19-execution/RUNBOOK.md
  audits/2026-09-19-execution/FINAL-VERIFICATION.md
  audits/2026-09-19-execution/progress.md
  audits/2026-09-19-execution/CONTINUATION.md
  audits/2026-09-19-execution/evidence/E17.md          (не переписывать)
  audits/2026-09-19-execution/evidence/E17-review.md   (не переписывать)
  audits/2026-09-19-execution/evidence/E17-repair-2-review.md (не переписывать)
  audits/2026-09-19-execution/evidence/E17-repair-3.md
  audits/2026-09-19-execution/evidence/E17-repair-3-review.md (Grok PASS; не переписывать)
  Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php

Snapshot (сверить git rev-parse / status, не верить строке):
  HEAD 8f2ac44c698fda429e30b03eabecdfc3164f9f31
  Product producer 8af4a433d8dc184d9deaf2128570882c71b85e85
  Dirty: P16.12 + E17-repair + E17-repair-2 + E17-repair-3. Чужой P16.12 не «чинить» в review.

Утверждения исполнителя (проверить по логам, не копировать как истину):

  Pint RUNBOOK `--test --format=json`: EXIT 0, remaining 0
    audits/2026-09-19-execution/evidence/E17-repair-3/pint.json

  PHPStan max: EXIT 0, `[OK] No errors`
    audits/2026-09-19-execution/evidence/E17-repair-3/phpstan.txt

  Arch `--testsuite=Arch`: EXIT 0; 70 passed (1293); 23.94s; seed 1789965553
    audits/2026-09-19-execution/evidence/E17-repair-3/suite-arch.txt

  Feature-spot: EXIT 0; 47 passed (246); 50.41s; seed 1789965694
    ClubVettingDrivers, AiCoreSchema, DurableDelivery, DigestWindow, Erasure, ClubDetectors, TimetableWriter
    audits/2026-09-19-execution/evidence/E17-repair-3/suite-feature-spot.txt

  Unit `--testsuite=Unit`: EXIT 0; 27 passed (182); 0.32s; seed 1789965764
    audits/2026-09-19-execution/evidence/E17-repair-3/suite-unit.txt

  Guard unchanged sha256 c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3
  `rg whereRaw|orWhereRaw Modules` пусто
  Settings via SettingsPort, не DB::table(set_definitions/set_values)
  Notify whereJsonContains; erasure paged get() (cursor() ломал TenantSqlGuard)

  Feature full / F-matrix / Deptrac / plan-lint: held с E17-repair-2 (seeds 1789933750 / 1789935290; Deptrac 0/0/5739; plan-lint 0 ERROR / 2 WARN)

ЖЁСТКИЕ ЗАПРЕТЫ:
  - Не ослаблять TenantSqlGuard. Не PHPStan baseline.
  - Не помечать P9.2 / P13.3 Done.
  - Не переписывать E00–E16, E17.md, E17-review.md, E17-repair-2-review.md, E17-repair-3-review.md (Grok PASS).
  - Новый файл: evidence/E17-repair-3-composer-review.md
  - Hosted CI = NOT_RUN (нет PR).

ЧТО ПРОВЕРИТЬ (корни):
  1. TenantSqlGuard всё ещё `\b(or|union|with)\b|--|/*/'` без blanket allowlist.
  2. Arch TenantBypassTest: нет whereRaw/orWhereRaw вне двух Platform write sites; нет table('set_values') вне Settings writer.
  3. whereJsonContains даёт bound `?` / `::jsonb` без quotes в школьном SQL.
  4. Clubs detectors: conjunctive SQL + SettingsPort в school/platform context, не ownership.foreign.
  5. Erasure не использует cursor() (backtrace без Eloquent).
  6. Q02 действительно 0 Pint remaining и PHPStan OK, не held.

КАК РАБОТАТЬ:
  Isolation RUNBOOK; exclusive edufy_test=0; docker compose exec -T app; test-artisan без голого `--`.
  Независимый rerun: Pint, PHPStan, Arch, 1–2 Feature-файла.
  Полный Feature не обязателен, если HEAD/dirty/hashes совпадают с E17-repair-3.md.

DoD review:
  - evidence/E17-repair-3-composer-review.md с командами, exit, counts, seed
  - E17 остаётся IN_PROGRESS, пока нет обоих review PASS; REOPENED owners не снимать
  - Hosted CI NOT_RUN; не коммитить
