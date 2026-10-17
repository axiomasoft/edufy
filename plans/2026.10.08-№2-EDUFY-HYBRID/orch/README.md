# Непрерывное исполнение Edufy через SwissKnifeMan orch

Этот индекс меняет организацию исполнения, а не задачи программы. Формулировки,
критерии, ограничения и rollback остаются в исходных `grok/03-C.md`, `04-D.md`,
`units.md` и static review. `QUEUE.json` ссылается на исходные номера; `prepare.py
source <ID>` возвращает их дословно. Hash исходников проверяет `prepare.py check`.
Это file-input workflow существующего conductor, как в Insiders Tasks; переноса
в новый planner-v4 и нового движка исполнения нет. По шаблонам workflow-craft это
dev-slice: impl → checks → групповой review → correction → commit/checkpoint.

## Начало и границы разрешения

По поручению владельца вопросы, требующие его входа/решения, накапливаются в
[QUESTIONS.md](QUESTIONS.md) для утреннего разбора. Продолжай независимую готовую
работу автоматически; ожидание ответа не разрешает закрыть blocked критерий.

Прочитай `STATE.json`, `CHECKS.md` и следующую карточку из `QUEUE.json`.
`prepared_only=true` означает, что эта подготовка не исполнила ни одной задачи.
Предыдущие A/B, шесть verified findings и F08a/F08b/F08c1 не сбрасываются.
Для reopened C проверяются только отсутствующие критерии; прежние результаты
остаются evidence с их SHA и ограничениями.

Новая команда владельца — довести весь план оркестратором, с grouped review и
оптимальными проверками. Она заменяет Grok-only routing, остановку координатора
после одной части и ручную паузу на C6.2/D4.1. Размер отдельного worker остаётся
ограниченным: один исходный пункт или его явно записанная законченная часть.
Внешние решения, frozen contracts, scope продукта и требования доказательства
этим не меняются. C6.2 independent acceptance обязателен перед D. Отсутствующие
LLM/voice/SocKit/payout и отложенный principal не превращаются в новые продукты.

Обычный native coordinator — сессия Codex GPT‑6.1‑Sol/xhigh. Не вызывать старый
`@edufy-orchestrator` agent-pack и Grok shell launcher: их роль/команды относятся
к прежней организации проекта. В проекте нет root Laravel app.

## Группы и модели

| Группа | Исходные пункты | Review и исправления |
|---|---|---|
| G01 / R01 | F08c2, остаток F08, F09/F10/F11, Government-часть F12 | Claude Code / sonnet / high |
| G02 / R02 | прочий F12, remaining F05, F02/F03, существующий blocker F16 | Claude Code / sonnet / high |
| G03 / R03 | F07/F15/F18 | Codex / gpt-6.1-sol / xhigh |
| G04 / R04 | remaining C4.2, подпункты C3.2 и сверка reopened C с прежними критериями | Codex / gpt-6.1-sol / xhigh |
| G05 / R05 | исходные подпункты C4.3/C5.2/C6.1 | Codex / gpt-6.1-sol / xhigh |
| G06 / R06 | C6.2#1–3; R06 исполняет исходный C6.2#4 по всей C | Codex / gpt-6.1-sol / xhigh |
| G07 / R07 | исходные подпункты D1.1/D2.1 | Claude Code / sonnet / high |
| G08 / R08 | исходные подпункты D2.2/D3.1/D3.2 | Codex / gpt-6.1-sol / xhigh |
| G09 / R09 | исходные подпункты D4.1 и итоговое независимое review | Codex / gpt-6.1-sol / xhigh |

Все обычные implementation/preparation/report-fixer/triage calls идут на
GPT‑6.1‑Sol/xhigh. Три Sonnet review-точки выбраны для Government/Files,
Commerce/durability и faults/concurrency. В остальных случаях модель не
заменяется автоматически. Review — отдельная read-only сессия; исправление
подтверждённых замечаний — отдельный executor call **на той же модели, что
проверяла группу**. Самостоятельная проверка исправившего агента не заменяет
повторный независимый verdict.

На группу максимум два завершённых review и одна owning correction. Возобновление
сохраняет историю и лимиты. Повторный review смотрит изменённые места/closure и
прошлые findings, а не весь репозиторий заново. Не запускать review на каждый
подпункт. `review.dynamic=false` и фиксированные options запрещают неожиданные
добавочные model calls. Подтверждённый Major/Blocker должен быть исправлен или
явно блокировать приёмку; лимит не превращает RED в GREEN.

## Порядок работы координатора

1. Зафиксируй HEAD и чужие dirty paths. Подготовку orchestration можно оформить
   отдельным scoped commit; не добавляй исходный untracked review и удаление
   `.composer-opt/chatom/packages/core`. На подготовке продукт не исполняется.
2. `python3 plans/2026.10.08-№2-EDUFY-HYBRID/orch/prepare.py next` показывает
   ready IDs. Бери первый; перед переходом к другой группе выполни ready review
   законченной группы. `depends_on` — обязательная граница, особенно C → D.
3. Прочитай исходный пункт. Перед реализацией проверь его prerequisites,
   consumers/dependencies/fixtures. Большой пункт раздели в STATE на дочерние
   законченные runs (`prepare <ID> --part <slug> --focus "точный прежний sub-scope"`),
   сохрани исходный ID, критерии и parent/child связь в `STATE.items.<ID>.children`.
   Новая строка child не подменяет исходный пункт. Parent
   done только после всех частей. Не переосмысливай бизнес-задачу при разбиении.
4. `prepare.py prepare <ID>` создаёт ignored runtime input/config и печатает
   **argv нативного conductor**. Проверь `argv + ["--dry-run"]`, затем выполни
   тот же argv без dry-run. Скрипт подготовки не запускает агентов. Не добавляй
   `--commit`: file-source регистрирует evidence, а commit делает координатор.
5. Сразу сохрани run_id в STATE. Наблюдай `orch conduct status --run <run_id>`
   через project launcher; resume — `orch conduct resume --run <run_id>`,
   а не новый запуск той же работы. Не повторяй завершённые calls. Отмена или
   ошибка транспорта — не результат и не завершённый review-раунд.
   Сохраняй invocation prefix исходного argv: для resume требуется тот же
   `orch --config <runtime.toml> conduct resume ...`, иначе локальный policy pack
   `controlled-audit` не находится. Перед review скопируй в execution worktree
   также supplementary coordinator evidence, созданную в основном checkout.
6. Прочитай настоящий stage-report и check evidence из native run. Убедись,
   что обязательные проверки исходного пункта действительно выполнены; одного
   `git diff --check` недостаточно. Короткий report/receipt/check refs сохраняй
   в `orch/results/<ID>.json`, длинные логи — ignored `storage/hybrid/`.
7. Координатор обновляет STATE и прежние status/result/handoff в том же
   объёме. Запиши status, run_id, base/head SHA, commands/exits/logs и остаток.
   Только после доказанного результата ставь done; partial/NOT RUN не GREEN.
   Затем scoped local commit своего результата. Не использовать `git add -A`,
   amend, force-push, merge main или deploy.
8. Для Rxx зафиксируй base **до первого изменения группы**, сохрани его в STATE,
   выполни `prepare.py prepare Rxx --base <sha>`. R06 проверяет всю C от её
   реального baseline, R09 — программу/итоговые contracts и evidence, а не только
   последний admin/docs diff. В source pack этих checkpoints входят исходные
   полные критерии приёмки; приложи reports предыдущих групп. Генератор закрепляет
   оба конца диапазона полными SHA: после correction новый head даёт новый input digest.
9. Findings сначала воспроизвести. `prepare.py prepare Rxx --fix --findings <путь>` готовит
   owning correction на модели reviewer. После affected checks — один повторный
   независимый review с прежним group base и новым head. Старый verdict не
   переписывай; счётчики и SHA обоих раундов остаются в STATE/results.
10. После GREEN группы — checkpoint по CHECKS.md, обычный fast-forward push в
    mirror и проверка SHA. Продолжай следующую разрешённую группу автоматически,
    не заканчивай всю сессию после worker commit или одного green review.

`STATE.md` — удобная таблица для человека; регенерируется `prepare.py render`
из STATE.json. Источник статусов — JSON, а не галочки. Канонический статус
предметной программы остаётся в прежнем `status.json` и owner results; очередь
не может своим done закрыть невыполненный original acceptance.

Native conductor требует чистое дерево до claim, в том числе для file-input;
`--adopt` с `--input` несовместим. При сохранённых посторонних dirty paths
используй один отдельный worktree исполнения. Команда
`prepare.py prepare <ID> --execution-root <worktree>` читает исходники и STATE
из основного checkout, а input/config/argv готовит для этого worktree. Допускается
только worktree того же Git-репозитория. Launcher/config и копия .private нужны
внутри него; документацию-источник не коммитить ради чистоты. Coordinator
коммитит product diff и переносит его fast-forward в рабочую ветку; обновления
STATE/results/handoff коммитит отдельно и синхронизирует до следующего claim.
Остановленный до claim run можно сохранить целиком в новом worktree и выполнить
native resume того же ID; relocation receipt фиксирует обе директории, исходный
run.json и журнал не переписываются. Исходный checkout сохраняет чужие changes.

Ignored native histories и evidence копируй в основной checkout через
`rsync -a --update`, без `--delete`: более новые coordinator receipts сохраняются.
Для coordinator maintenance используй отдельные имена файлов; общий старый log
из worktree не должен стирать дописанную в основном checkout историю. После
копирования проверь наличие отчёта, актуальных checks и соответствие hashes.

Если исходный пункт заблокирован внешним входом, запиши доказательство и не
выдавай за done. Зависимые пункты не запускаются. Можно закончить независимые
ветки до C6.2, записав причину недоступного review/родителя. Для review уже
реализованной части группа должна явно назвать, какие требования остаются
blocked; такой verdict не означает полного закрытия original finding.
Если ready работ больше нет — остановись с перечнем реальных входов, которые
нужны от владельца. Полное завершение допустимо только при исходных критериях,
а не при исчерпании доступных providers.

В review input V2 executor относится только к read-only подготовке: диапазон,
required sources, доступность evidence и явно открытые blockers. Его PASS не
является reviewer verdict или приёмкой original implementation. Отдельный
reviewer проверяет исходные критерии и доступный code scope; координатор сохраняет
оба результата и не закрывает заблокированные требования. Implementation/fixer
V2 по-прежнему требует всех применимых исходных критериев.

## Среда и переносимость

Исходный untracked static review остаётся неизменным в основном checkout.
Его точная копия хранится в `sources/review-C-static-2026-10-16.original.md`;
`QUEUE.source_archives` связывает её с прежним source path. `prepare.py` использует
копию только при отсутствии оригинала и проверяет прежний SHA-256 при каждом
чтении. Изменённый оригинал не маскируется fallback. Это подготовка durable source
package, а не fresh-clone или C6.2 acceptance; остальная трассировка F18 остаётся OPEN.

Используется существующий marketplace channel, новый набор skills не подключается.
`orch` — установленный CLI unit того же SwissKnifeMan hub, не отсутствующий
marketplace plugin `orch@…`. `prepare.py` вызывает только project launcher и
создаёт engine-native exec/v1 input. Runtime config с абсолютными путями остаётся
ignored и создаётся заново на каждой машине. Codex executor получает доступ к
Docker по trusted host profile текущего проекта; review остаётся read-only.

Проверка доступности — native dry-run, launcher verify, orch doctor, model route
и CLI auth status. Это не платный end-to-end model run и не гарантия будущей квоты.
Нельзя сообщать, что worker уже исполнялся, по одному dry-run. Отчёт подготовки —
`ENVIRONMENT.json`.

## OPT01: применение на следующей границе

Дополнительная оптимизация исполнения описана в [OPTIMIZATION.md](OPTIMIZATION.md),
операционные шаблоны — в [EXECUTION.md](EXECUTION.md). Это не Rxx, не закрытие
finding и не новая очередь. Прежние источники, критерии, маршруты, review budgets,
CHECKS cadence и C6.2 → D остаются обязательными.

Координатор включает guidance только после проверки и интеграции на границе
завершённого native run. Уже запущенный worker продолжает по своему frozen input;
его input/config и проверяемый source нельзя менять ради этой оптимизации.
Не останавливать текущую работу и не синхронизировать docs в тестируемое дерево.

На следующем claim координатор добавляет в существующий native input короткий
handoff по [шаблону](EXECUTION.md#handoff): точный sub-scope исходного ID,
проверенные prerequisites/fixture refs, closure прежнего GREEN, обязательные
проверки и остаток parent. Worker читает обязательные `reads` полностью; дополнительные
источники — по нужным символам и owning paths. Не копировать туда всю историю.
Сам playbook читать по роли/нужному разделу, не добавлять целиком в каждый input.

Во время worker координатор наблюдает native status/progress, проверяет доступность
evidence и готовит только ближайший конкретный scope. Product/helper code остаётся
за native workers. Независимые read-only/docs задачи допустимы по
[матрице ресурсов](EXECUTION.md#parallelism); DB/suites/gate и изменения их closure
остаются последовательными. Новых разрешений, review или gates OPT01 не добавляет.
