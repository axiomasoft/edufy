# A4.2 — доказать независимую работу модулей
iteration: A4.2  base: 71a1ab0074b346562b5cbf795a53da8a8c373501  head: (commit A4.2, см. status.json iterations["A4.2"] / git log)  status: ready_for_review
previous: A4.1 ready_for_review (head 71a1ab00 записан в status.json). A2.5 gate по-прежнему отложен владельцем (DEVIATION).
paths:
  modules/school/{SchoolOrg/database/migrations/2026_09_13_020139_add_homeroom_staff_id_to_org_classes_table.php (новая, колонка),
  Contingent/database/migrations/2026_09_13_020140_add_homeroom_staff_fk_to_org_classes_table.php (перенесена из SchoolOrg, только FK),
  Journal/database/migrations/2026_09_13_040109_add_scale_fk_to_idt_class_subjects_table.php (перенесена из SchoolOrg)} — A4.1-3, только внутри school;
  architecture/manifests/data-ownership.json + apps/*/bootstrap/catalog/data-ownership.json (manifest --write);
  tools/bin/workspace (W9), tools/tests/workspace-negatives.sh (+W9); tools/bin/test (trace, junit class map, empty selection = no-tests);
  tools/bin/lib/test-ledger.php (результат в любой поздней секции); packages/testing/src/{AssertsRunIsolation.php (новый), ServiceTestCase.php (trace)};
  modules/school/Journal/tests/Feature/Isolation/JournalRunsAloneTest.php, modules/government/Government/tests/Feature/Isolation/GovernmentRunsAloneTest.php;
  tools/tests/module-independence.sh (новый); .github/workflows/tests.yml (шаг в test-contours); docs/03_Dev/Test_Strategy.md;
  architecture/ledger/{hybrid-progress.json (runtime_links.a4_2), test-migration.json (a4_2)}; grok/{iteration.md,commands.md,results/A4.2.json}; status.json; handoff.md
ledger: hybrid-progress a4_2 — 8 data links school→school (FK migrations) → local по новым путям; test-migration a4_2 — 2 новых теста (moved, с результатом),
  4 файла Contingent/Timetable зелёные и в application, module-independence.sh, workspace-negatives.sh. `test ledger` 0 violations (453 файла).
checks:
  | команда | exit | counts |
  | tools/tests/module-independence.sh (a42ind2) | 0 | 42/42 (P1–P4, N1–N5) |
  | module batch b1 (21×3) | mixed | 19 passed, 0 failed, 44 no-tests (всё deferred); 97/97 tests |
  | scratch-проба замыканий SchoolOrg/Timetable/Contingent/Analytics (application) | 0 | 4/4 мигрируют одни |
  | tools/tests/test-runner.sh | 0 | 16/16 |
  | tools/tests/db-clean-install.sh | 0 | 36/36 (fks 215, matrix 824/0) |
  | service school/government boot, component | 0 | 3/3, 3/3, 6/6, 6/6 |
  | isolation ×15 | 0 | 15/15 |
  | workspace check / manifest --check / negatives | 0 | OK / no changes / 15 pass |
  | packages/testing; php -l; pint | 0 | 11 tests; 0; 0 |
not_run: CI на GitHub (только push); история миграций существующих установок (A3.1-7).
blocked: —
decisions_needed: A4.2-1 (split 020140: имя FK-миграции сохранено в Contingent, колонка — новая 020139), A4.2-2 (W9 постоянное правило),
  A4.2-3 (новые module-тесты в ledger как moved с результатом в поздней секции) — results/A4.2.json.
rollback: git revert коммита A4.2; `tools/bin/workspace manifest --write` восстанавливает каталоги.
