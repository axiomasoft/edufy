# B5.1 — исправления F1–F11, цикл 1

Статус: **ready_for_review**, review: **needs_changes** до независимой приёмки.
База свежего clone: `094b467960afc07b30fdacb12830e3dc799f5610`.
Исходный [вердикт](review-B-verdict.md) сохранён без изменений.
Следующая работа — независимый recheck B5.1; волна C не начата.

| Finding | Изменение | Воспроизведение → фактическая проверка |
|---|---|---|
| F1 | Durable результаты каждого получателя, общий terminal state, дедуп canonical id | До: 2 ids → 1 submit/confirmed. После: 2 submit/confirmed; отказ первого сохраняет доставку второму; merge + canonical без лишней отправки. |
| F2 | Принятый отзыв завершает submitting; повторная проверка после resolve и перед submit | До: отзыв в resolve → 1 submit. После: 0 calls/failed; resolve выполняется вне SQL transaction. |
| F3 | Session advisory lock отличает активного worker от recovery; результаты acceptance сохраняются | До: конкурирующий процесс → повтор одного key. После: реальные два процесса/соединения → 1 submit/confirmed. Timeout-after-accept остаётся uncertain без resubmit. |
| F4 | Platform использует общий fenced relay/job; completion атомарен с inbox/effect; integration владеет retry | До: old local claim → effect при integration pending. После: 11 real SQL probes PASS: rollback, stale/expired/reclaimed lease, конкурентный reclaim под effect lock, recovery и один retry owner. |
| F5 | Capability и service slices согласованы; EventRegistry binding доступен Notifications | До: runtime image not_in_service_catalog. После: actual interface, nonempty/empty sweep и worker в image под notifications_runtime exit 0; component registry test. |
| F6 | Owner publication под lock атомарен; узкое carrier правило только для owner path | До: Platform image TenantGuard. После: actual interface, nonempty/empty sweep и worker под platform_runtime exit 0; raw/foreign SQL negatives остаются. |
| F7 | Child IDs через Identity port до local membership query; exemption использует только local subjects | До: own Director → 42P01 на idt_parent_links. После: School component 8/99: собственный Director, аккаунт без роли, чужая школа; foreign relation/grant не добавлены. |
| F8 | Historical exclusions привязаны к literal file/line/offset/table/hash | До: новый SQL в blocked файле скрыт. После: temporary fixture ловит новый foreign SQL, включая такой же literal рядом; историческая disposition сохранена. Baseline shrink 17→12, cap 19. |
| F9 | Manifest/inventory/provisioning согласованы для 28 policy carriers, 2 Notifications и 3 Platform relations | До: clean verify 33 V1. После: provision → migrate all → catalog → verify: V1–V7=0; real LOGIN matrix 868/868. |
| F10 | Удалены 5 stale baseline entries; region negative перенесён к Government owner; dispatch статически явный | До: static-arch 2 failed/9. После: 10 rules, 0 failed/errors; SchoolOrg и Government scoped negatives PASS, broad exclusion/tenant guard weakening отсутствуют. |
| F11 | Runner готовит real K1 и owner schemas/LOGIN; Identity fixture работает отдельным процессом | До: Government 3F000, 0 assertions. После: Government scoped 2/11, within-ministry positive, вне scope negative, неизвестный K1 id=23503; foreign ORM в Government не подключена. |

Команды, PHP, exit/counts/deferred, TEST_RUN_ID, input hashes и checked SHA:
[results/B5.1-fix-1.json](results/B5.1-fix-1.json).
Полные логи вне git: `/tmp/edufy-b-fix-evidence`; passwords не включены в пакет.

Application через `tools/bin/test`, PHP 8.5.8, exit 0, failed/errors/skipped 0:
Notifications **20/108** (deferred **9**), Platform **98/550**, Files **16/114**;
Government scoped **2/11**, SchoolOrg scoped **4/7**.
Component: School **8/99**, Platform **7/54**, Notifications **8/52**,
Files **7/44**, Government **7/52**; Notifications boot **3/8**.
Government deferred 15 и SchoolOrg deferred 4 также не считаются PASS.

PHP 8.4.26: static-arch, ledger, workspace, contracts и contract doubles exit 0;
fresh PG16 catalog 461 relations/44 functions/110 triggers/227 FKs,
verify V1–V7=0, matrix 868/868, K1 15/0, K2 19/0.
K1/K2 guards и owner audit/outbox/lifecycle acceptance затронуты и перепроверены;
неизменённая волна A целиком повторно не запускалась.
Images: Notifications 81 packages/4525 classes, Platform 81/4541, violations 0.
Mandatory crisis проверен через owner intent: AI unavailable, optional preferences
и daily digest не блокируют доставку; отказ одного recipient не теряет другого.

Остаток: независимая перепроверка F1–F11 и зелёный Actions с ci-gate.
Живой run перед push: **38133103193 failure**, billing annotation,
runner_id=0, steps=[]; это не блокирует исправления, но запрещает accepted.
Девять deferred Notifications fixtures не запускались; их общая миграция не начата.
Это первый fix→recheck цикл из разрешённых максимум двух; спорный остаток
после лимита передаётся владельцу. PR #14 draft, merge/main/force-push/deploy запрещены.

## CI на зеркале — уточнение после первого запуска

[Run 38137432845](https://github.com/edufier/edufy/actions/runs/38137432845)
на `af99a948`: 15 jobs success, 23 failure, включая CI gate. Runners стартовали.
Владелец добавил CHATOM_TOKEN; workflow теперь скачивает исходный pinned SHA
Chatom до установки зависимостей. Service jobs устанавливают также отдельно
объявленные fixture-owner apps, устраняя отсутствие Identity vendor для F11
и owner-boundary тестов Notifications/School. PHP/lock/pin не обновлялись.
Команды и оставшиеся CI ошибки — [results/B5.1-ci-followup.json](results/B5.1-ci-followup.json).
Повторный CI проверяет эти изменения; accepted/done не выставлены.

## Разделение Government contours

На зеркале [run 38141815928](https://github.com/edufier/edufy/actions/runs/38141815928)
(`72d82c68`) скачивание pinned Chatom, DB clean install и suite jobs
Notifications/Platform/Community прошли. Итог: 18 jobs success, 20 failure, CI gate failure.
Government выявил совместный запуск строгого owner-only inventory и owner-boundary
fixture в одной БД. Manifest теперь объявляет isolated_tests, wrapper запускает
все тесты в двух отдельных marked run databases, module-independence выбирает
строгий контур явно. Тесты остались на месте, guard и assertions не ослаблялись.
Локально полный Government wrapper: 8/8 контуров, exit0; отдельные результаты
3/30 owner-only, 5/29 owner-boundary, component7/52, PHP8.5.8, skipped0.
Счётчики и команды — [results/B5.1-ci-contours.json](results/B5.1-ci-contours.json).
Завершённые проверки и достаточный для облачного продолжения пакет находятся
в git; локальные /tmp логи не являются зависимостью исполнения.

## Финальный mirror CI

[Run 38142682020](https://github.com/edufier/edufy/actions/runs/38142682020),
проверенный code SHA `ec12722107f52695be5a9756c4edea4234027cc7`: **19 success / 19 failure**, CI gate failure.
DB clean install и полные service-suite jobs Government, Notifications, Platform,
Community — success. Токен Chatom работает, исходный pin сохранён.
Government 8/8 contours; owner-only inventory проверяется отдельно от real K1 fixtures.
Девять Notifications deferred не считаются PASS. Остались lock branch independence,
shadow dependencies, 11 Deptrac violations, Marketplace/Timetable fixtures, runner
и CI negatives. [Финальная сводка](results/B5.1-mirror-ci.json) содержит job URLs,
команды, TEST_RUN_ID из логов и результаты, необходимые облачному агенту.
Следующая работа — независимый recheck B5.1; review needs_changes и status ready_for_review сохранены.
Этот финальный документальный commit не меняет проверенный код.
