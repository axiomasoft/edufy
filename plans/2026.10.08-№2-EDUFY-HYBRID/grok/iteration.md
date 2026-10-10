# B1.2 — per-consumer retry/fencing и replay
base: c4d7a78d81bf5d68cf4c3fa65d57ea47952d5202  head: 9f79a3f0bf46f3d859e2cf378e2cb78475bba60a  status: done
paths: packages/outbox, tools/bin/db, tools/tests/delivery-fence.php, tools/tests/delivery-fence.sh, architecture/manifests/data-ownership.json, architecture/manifests/requirement-transitions.json, docs/03_Dev/Database_Schema (Edufy).md, docs/03_Dev/design/contracts/domain-events-v1.md
ledger: no code-link disposition change. No pending:B1.2 test files. New integration functions and cursors, plus carrier_intents, are classified in data-ownership. EVENT-RETRY status is delivery_protocol_B1.2. INV-120 historical PASS was not rewritten.
checks: | php8.5 tools/bin/workspace check | 0 | OK | ; | php8.5 tools/tests/static-arch/run.php | 0 | 9 rules, 0 failed | ; | php8.5 tools/bin/test ledger | 0 | 455 files, violations 0 | ; | tools/tests/delivery-fence.sh TEST_RUN_ID=b12fence2 | 0 | 20 passed, 0 failed | ; | tools/tests/outbox-transport.sh TEST_RUN_ID=b12keep1 | 0 | 8/8, worker_exit=0, jobs_left=0 | ; | tools/tests/db-clean-install.sh TEST_RUN_ID=b12clean1 | 0 | 36/36, relations=385 functions=29 fks=215 violations=[], matrix 824/0 | ; | container-sweep platform | 0 | binding 0 | ; | container-sweep school | 0 | binding 0, unavailable 1 | ; | container-sweep notifications | 0 | binding 0 |
not_run: образы сервисов не собирались. GitHub Actions не запускался. DomainEventsTest остаётся pending:B4.1 и не переписывался.
blocked:
decisions_needed:
rollback: git revert коммита B1.2. Колонки и функции integration аддитивны; appendevt(text, uuid, text, integer, text[]) сохранён; старый payload не переписывается. Dev-БД не менялась.
