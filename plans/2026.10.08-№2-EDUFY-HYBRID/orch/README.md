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

Подробные команды и recovery — [операционный порядок](EXECUTION.md#coordinator).

1. Зафиксируй HEAD и чужие dirty paths. Подготовку можно оформить отдельным scoped
   commit без исходного untracked review и удаления `.composer-opt/chatom/packages/core`;
   на подготовке продукт не исполняется.
2. Бери первый ready ID из `prepare.py next`; перед другой группой — ready review
   законченной группы. Соблюдай `depends_on`, особенно C → D.
3. Прочитай исходный пункт, prerequisites, consumers/dependencies/fixtures. Большой
   пункт дели только на законченные children в STATE с прежними ID/criteria и
   parent/child связью; parent done только после всех частей, без переосмысления задачи.
4. `prepare.py prepare <ID>` готовит input/config и native argv, не запускает агентов.
   Проверь этот argv с `--dry-run`, затем запускай без него; `--commit` не добавляй.
5. Сразу запиши run_id в STATE. Наблюдай native status; resume — тот же run и config
   prefix. Завершённые calls не повторяй; отмена/transport error не результат и не review.
   До review перенеси supplementary coordinator evidence в execution worktree.
6. Проверь настоящий stage-report и выполнение исходных checks; одного diff check
   недостаточно. Короткий report/receipt/check refs — `orch/results/<ID>.json`,
   длинные logs — ignored `storage/hybrid/`.
7. Только coordinator обновляет STATE и прежние status/result/handoff: status, run_id,
   base/head SHA, commands/exits/logs, остаток. Только доказанный результат — done;
   partial/NOT RUN не GREEN. Затем scoped local commit; без `git add -A`, amend,
   force-push, merge main и deploy.
8. Для Rxx сохрани base до первого изменения группы и готовь review с `--base <sha>`.
   R06 — вся C от реального baseline; R09 — программа, итоговые contracts/evidence,
   а не последний docs diff. Полные исходные criteria и предыдущие group reports
   обязательны. Оба endpoint — полные SHA; correction head меняет input digest.
9. Findings сначала воспроизведи; `--fix --findings <путь>` — отдельная owning
   correction на модели reviewer. После affected checks — один независимый повторный
   review с прежним base/новым head; прежний verdict, счётчики и SHA сохраняются.
10. После GREEN группы — CHECKS checkpoint, обычный fast-forward push в mirror,
    проверка SHA и следующая разрешённая группа. Не заканчивай сессию после одного
    worker commit/review.

`STATE.md` — удобная таблица для человека; регенерируется `prepare.py render`
из STATE.json. Источник статусов — JSON, а не галочки. Канонический статус
предметной программы остаётся в прежнем `status.json` и owner results; очередь
не может своим done закрыть невыполненный original acceptance.

Native claim требует чистое дерево; `--adopt` несовместим с `--input`. При чужих
changes используй отдельный worktree того же Git repo с launcher/config/.private;
источники и STATE остаются в основном checkout. Product commit переносит coordinator
fast-forward; STATE/results/handoff коммитит отдельно и синхронизирует до claim.
Не коммить source docs ради чистоты. При relocation остановленного до claim run
сохрани тот же ID, receipt обеих директорий и исходные run.json/journal без переписи.
Evidence копируй `rsync -a --update` без `--delete`, с отдельными maintenance filenames;
проверь report/checks/hashes, сохрани чужие changes и более новые receipts.
Команды и пояснения — [worktree/recovery](EXECUTION.md#worktree).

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

Static review — read-only оригинал; `sources/review-C-static-2026-10-16.original.md`
через `QUEUE.source_archives` используется только при его отсутствии с проверкой
прежнего SHA-256 на каждом чтении. Changed original не маскировать. Это durable
source package preparation; fresh-clone/C6.2 acceptance не заявлять, F18 OPEN.
Используй существующие marketplace channel, skills и project launcher, engine-native
exec/v1 и ignored machine-local runtime config. Docker доступен Codex executor по
trusted host profile; review read-only. Проверка среды — native dry-run, launcher
verify, orch doctor, route/auth status; это не paid run, исполнение worker или гарантия
квоты. Отчёт — `ENVIRONMENT.json`; детали — [среда](EXECUTION.md#portability).

## OPT01: применение на следующей границе

[OPTIMIZATION.md](OPTIMIZATION.md) — supplementary support, не Rxx/finding/очередь.
Источники, criteria, routes, review budgets, CHECKS cadence и C6.2 → D обязательны.
Coordinator интегрирует guidance после проверки на boundary завершённого native run;
live input/config/tested source не меняет, работу не останавливает, docs в тестируемое
дерево не синхронизирует. Новых разрешений, review или gates нет.

Следующий input получает короткий [handoff](EXECUTION.md#handoff): точный original
sub-scope, проверенные prerequisites/fixtures, прежняя GREEN closure, required checks
и остаток parent. Worker читает все mandatory reads; дополнительные sources — по
нужным символам/owning paths, без всей истории. EXECUTION читать по роли/разделу,
не добавлять целиком в каждый input. Coordinator наблюдает status/progress/evidence,
готовит только ближайший scope; product/helper code — native worker. Независимые
read-only/docs допустимы по [ресурсам](EXECUTION.md#parallelism); DB/suites/gate и
изменения их closure последовательны.
