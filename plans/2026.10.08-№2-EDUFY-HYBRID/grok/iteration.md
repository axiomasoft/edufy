# A-review-fix — исправления по независимому ревью волны A (`review-A-verdict.md`)
base: b6c6e715def4ac6eec780d89cb28334552722dcd  head: этот коммит (см. git log / отчёт push)  status: ready_for_review
Решения владельца на входе: R1 = НЕТ ОТВЕТА, R2 = НЕТ ОТВЕТА; COMMIT в промте не заполнен, после прогона владелец разрешил «коммит и пуш всего в ветку» (один commit, без PR/merge). T5 и T3(a) не выполнялись; T7 — только код (draft PR и прогон Actions не созданы).
Статус `done` не ставится: повторное ревью — по F1–F7.

paths: .ai/guidelines/agent-entrypoint.md, AGENTS.md, CLAUDE.md (сборка); .github/workflows/tests.yml (ci-gate, fetch-case); Makefile, compose.yaml, phpunit.xml, phpstan.neon, deptrac.yaml (LEGACY);
  apps/*/composer.lock (15; runtime→kernel и Seeders), apps/*/service.json (15; suites_absent); architecture/manifests/private-packages.json; architecture/ledger/hybrid-progress.json (runtime_stubs);
  modules/{school/SchoolOrg,content/ContentStudio}/composer.json; modules/platform/Platform/src/{PlatformServiceProvider.php,Infrastructure/Unavailable/*};
  packages/runtime/{composer.json,src/RuntimeServiceProvider.php,src/Unavailable/*,tests/RuntimeTest.php};
  tools/bin/{isolation,test}; tools/tests/{isolation-gate.php,ci-negatives.sh,test-runner.sh,service-suites.sh,container-sweep.php,container-sweep.known.json,ci-gate.php};
  plans …/grok/{wave-A-summary.md,review-A.md,iteration.md,results/A-review-fix.json}, status.json, handoff.md. Не тронуты: bootstrap/, scripts/hybrid/, dev .env/БД.
ledger: hybrid-progress.json → новый раздел `runtime_stubs` (5 заглушек: 3 × `pending:B1.1`, 2 × `pending:B4.2`; blocked:R2 StateMachinePort, 28 классов). A1-ledger и test-migration не менялись (violations 0).

## Находки
| ID | Статус | Факт |
|---|---|---|
| F1 | **not_done** | T5 требует R1 (нет ответа). Tenant/FSM/settings guards по-прежнему только в `apps/platform`; записано в summary §3 и review-A §4 |
| F2 | **fixed частично** | EventBus/EventRegistry/AuditPort → runtime `Unavailable*` (`bindIf`); platform AccountRetentionClock/LifecycleSchoolDirectory → `Unavailable*`; gate container sweep. **Открыто:** StateMachinePort вне platform (R2) — 28 классов (school 16, public 12) в shrink-only `container-sweep.known.json`. `NotificationChannel` — enum, привязывать нечего |
| F3 | fixed | Seeders-маппинги удалены (SchoolOrg, ContentStudio), локи school/content обновлены; свежий clone: composer install ×15, isolation+gate 15/15; без правки воспроизведено 1 (school cda) |
| F4 | **fixed частично** | job `ci-gate` + `tools/tests/ci-gate.php` + 11 негативов; draft PR и прогон Actions **не выполнены**; ожидается красный `quality` (pint, 957/3126 файлов PR) |
| F5 | fixed | gate берёт модули из `service.json`, `report.service == имя файла`, `scanned_php_files > 0`; 6 негативов |
| F6 | fixed | позитивный контроль B1 + регекс `unknown_class_refs=[1-9]`; без T1 контроль падает (воспроизведено: gate exit 1) |
| F7 | fixed | `discovered==0` у не-skeleton → failed, кроме `suites_absent` (16 записей в 12 service.json); test-runner N10b/N10c |
| M1, M2, M4 | fixed | moderation убран из consumers и fetch-case; entrypoint обновлён, `build-agent-docs.sh` exit 0; LEGACY-пометки в 5 файлах |
| F8 | fixed | wave-A-summary §2/§3/§4/§7, review-A §2/§3/§4 |
| F9, F10 | предел записан | summary §4: роли без БД/с sync-очередью, deptrac uncovered 5194 |

## Задачи
| Задача | Статус | Критерий «Готово» (факт) |
|---|---|---|
| T1 | done | workspace check 0; fresh clone: isolation+gate 15/15 (exit 0) |
| T2 | done | ci-negatives 45/45; новые негативы падают (exit 1/2 показаны в логе); контроль без T1 падает (gate exit 1) |
| T3 | частично | (a) не выполнено (R2); (b),(c) выполнены; sweep: `binding=0` во всех 14+1 apps, 28 классов blocked:R2 |
| T4 | done | sweep 15/15 exit 0; негативы B8 (3) падают; suite `service <s> container` в service-suites |
| T5 | **not_done** | R1 без ответа |
| T6 | done | test-runner 18/18; service-suites 15× exit 0, 0 failed |
| T7 | **частично** | ci-gate готов; PR/Actions не созданы (нет commit/push) |
| T8 | done | workspace check 0, manifest 0, build-agent-docs 0 |
| T9 | done | документы исправлены; образ school пересобран (inventory 85 пакетов / 5388 классов / 0 нарушений), роли 4/4, образ и base удалены по label (0 осталось) |

checks: | команда | exit | counts |
|---|---|---|
| `workspace check` / `manifest --check` | 0 / 0 | OK / no changes |
| `workspace-negatives.sh` | 0 | 15/0 |
| `contracts check` / `contracts-negatives.sh` | 0 / 0 | 215 ops, 43 events, 5764 размечено, errors 0 / 20/0 |
| `isolation ×15 + isolation-gate` (свежий clone) | 0 ×15 | 15/15 |
| `container-sweep ×15` (свежий clone) | 0 ×15 | 15/15; blocked 28 (school 16, public 12) |
| `ci-negatives.sh` | 0 | 45/0 (было 24; один прогон с transient PHPStan «Child process error», повтор зелёный) |
| `deptrac` | 0 | violations 0, skipped 1673, uncovered 5194, allowed 4772 |
| `static-arch/run.php` | 0 | 8 правил, 0 failed |
| `db-clean-install.sh` | 0 | 36/0; matrix 824/824, 0 miss |
| `test ledger` | 0 | 454: moved 15, obsolete 19, pending 399, replaced_by 21; violations 0 |
| `test-runner.sh` / `module-independence.sh` | 0 / 0 | 18/0 / 42/0 |
| `service-suites.sh ×15` | 0 ×15 | 108 suites: passed 65, no-tests 37, skeleton 6, failed 0 (93 + 15 container) |
| `packages/runtime RuntimeTest` (из apps/school vendor) | 0 | 19 tests, 46 assertions |
| `image build/inventory school` + роли | 0 | inventory 0 нарушений; http 200, worker 0, scheduler 0 (`CACHE_STORE=array`; без него 1 — мьютекс в БД), console 0 |
| `pint --test` на изменённых файлах | **1** | замечания в PlatformServiceProvider, RuntimeServiceProvider, container-sweep.php — стиль репозитория (`! $x`, порядок use) ≠ Laravel preset; 957/3126 файлов полного diff PR падают (до моей правки) |

not_run: GitHub Actions / draft PR / `gh run watch` (нет commit/push); T5; T3(a); `install-rerun.sh`, `lock-branch-independence.sh`, `fetch-private-negatives.sh` (вне списка); образы 14 других сервисов; роли с БД под runtime LOGIN.
blocked: R1 → T5/F1; R2 → T3(a)/28 классов; COMMIT → T7 (PR, Actions). Входов, которые мог бы дать только внешний сервис, нет.
decisions_needed:
  - R1, R2, COMMIT (заполнить строки промта; ответ нужен до T5, T3a, T7).
  - Порты platform `AccountRetentionClock` (данные identity) и `LifecycleSchoolDirectory` (данные school): межсервисного контракта нет (новая связь, README §2.4). Сейчас Unavailable `pending:B4.2`. → объявить контракт в B4.2 или оставить локальные реализации?
  - Pint: 957 из 3126 файлов PR не проходят Laravel preset, `pint.json` нет. → `pint.json` под фактический стиль / baseline / массовое форматирование? Без решения `quality` и `ci-gate` на draft PR красные.
rollback: вернуть изменённые файлы (`git checkout -- <paths>`, удалить `packages/runtime/src/Unavailable/`, `modules/platform/Platform/src/Infrastructure/Unavailable/`, `tools/tests/{container-sweep.php,container-sweep.known.json,ci-gate.php}`); locks — `composer update --lock` в apps/*; БД и образы не затронуты (одноразовые, удалены).
