# Задание: ускорить проверки Edufy без потери достоверности

Это готовое поручение для **отдельной сессии реализации**. В сессии проектирования 2026-10-30
оно не исполнялось. Передача этого текста исполнителю означает работу над tooling Edufy;
она не возобновляет остановленный F1 и не разрешает deployment/product rollout.

## Цель и границы

Работай в `/home/vostrikov/projects/edufy`. Уменьши wall time адресной разработки и
интеграционных проверок, сохранив обнаружение дефектов, isolation, актуальность vendor и
честные результаты. Доведи выбранные улучшения до кода, адресных проверок и измеримого отчёта.
Сначала измерь; не обещай заранее процент ускорения и не создавай ещё одну систему runners.

Используй субагентов для независимого анализа selection/setup и итогового review. Общие
`tools/bin/test`, `suite`, `gate` и CI меняет один интегратор; тяжёлые запуски координируются.
Chatom/AgenTools/Loqum и прочие upstream-проекты, продуктовые N1–B2, новые dependency pins,
схемы домена, release images и отключение required CI — вне этой задачи.

Прочитай AGENTS.md, `plans/ACTIVE.md`, актуальную секцию `docs/03_Dev/Test_Strategy.md`, затем
[README](README.md), [harness](harness-analysis.md), [selection](selection-analysis.md),
[timings](timing-evidence.md) и
[validation-map](../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md).
Сверь фактический HEAD и код: отчёт датирован, номера строк могут сдвинуться. Сохрани чужие
изменения; исходная dirty `.gitignore` не принадлежит этой работе. При необходимости используй
отдельный checkout. Не выполняй full gate для знакомства с проектом.

## O0. Сделать стоимость видимой и поймать плохой старт

Встрой минимальные timing spans в существующий harness: lock wait, image/container/PG readiness,
vendor sync/hash/install/autoload, discovery, provision/migrate, assertions, trace и cleanup.
Нужны внешний wall, monotonic durations, вложенность/overlap, outcome и stop reason; сумма
не должна ошибочно складывать параллельные/вложенные интервалы. Failure/interrupt/timeout также
сохраняются. Не записывай DSN passwords, keys, transcript или полное чувствительное окружение.

Дешёвый preflight сообщает missing image/vendor/lock drift, UID и write permissions,
предстоящий install и занятый heavy lock до дорогой работы. Не чинит окружение серией слепых
retry, не меняет Docker endpoint и права всего дерева. Время ожидания lock видно отдельно;
ограниченное ожидание/abort не убивает чужой run и не становится PASS.

Начальный benchmark: одна существующая static-negative workload и один короткий PostgreSQL
filter, concurrency=1. Одна cold и две warm попытки на вариант, максимум 120 s на попытку и
15 минут суммарно на experiment. Timeout — данные для диагностики, не повод наращивать лимит.
Cold/warm означают явно описанное состояние cache; не очищай общие host caches/volumes.
Если нужного baseline в бюджете нет, зафиксируй это и продолжи source-level исправление причины;
не выдумывай speedup. Отдельные correctness tests выбирай по затронутому риску.

## O1. Выбирать нужные проверки, сохраняя обратные зависимости

Развивай `tools/bin/impact` и существующие manifests/selector. Раздели task diff, PR diff и
qualification scope. Сохрани unknown/global fallback. Результат выбора содержит changed paths,
reason/edges, selected modules/services/contours и ограничения — кратко, без нового слоя receipts.

Нужны local module dependencies, обратные consumer/owner-fixture edges и contract/event
consumers. При удалении/переносе edge используй union baseline/candidate либо безопасное расширение.
Нельзя анализировать old HEAD по незаметно чужой текущей topology. Generated metadata сужается
только после доказанной derivation/semantic delta; существующий `--ledger-base` не означает
что вся папка architecture безопасна. New/unknown files и динамические связи остаются явными.

Сначала shadow selection без отмены существующих широких outcomes. Counterexamples:
implementation-only owner change, удалённый consumer edge, переезд модуля, shared package,
stale generated graph, native ledger append и недопустимое изменение старых rows, unknown path,
empty selection, dirty/untracked candidate. Доказательство — нужные fault/consumer scenarios
попадают в выбор; совпадение одного успешного subset с broad PASS недостаточно.

## O2. Убрать повторный setup серии адресных запусков

Расширь существующий `suite`/runner ограниченным batch нескольких tuples, если O0 подтверждает
выгоду. Интерфейс спроектируй по local patterns; в текущем отчёте нового CLI ещё нет.
Один run-owned Compose project, последовательные tuples, отдельные DB/storage/run IDs,
свежий PHP child на tuple. Общий tools/PG lifecycle допускается без общего application state.
Сохрани итог каждого tuple и общий fail-closed exit, cleanup при сигнале и failure.

Подготовка fixture vendors должна учитывать реальные выбранные cases. Используй существующий
framework discovery oracle (`filteredOwnerBoundaryTests`), не самописную интерпретацию regex.
Разреши bootstrap только минимально необходимого dependency closure; если discovery требует
вендора владельца, не создавай циклическую зависимость «узнать owners до доступного discovery».
Fallback — прежний service union. Owner-only и owner-boundary composition остаются отдельными.

Сравни с canonical serial: test IDs/datasets, assertions/outcomes, providers, owners,
schema/role boundaries и cleanup. Zero tests/ambiguous selector/discovery failure — не PASS.
Не удаляй application/integration overlap без отдельного доказательства соответствующих гарантий.

## O3. Сократить повторное hashing/vendor только по профилю

Если O0 показывает существенную стоимость, объединяй подготовку в пределах неизменного
run snapshot с проверяемым manifest. Не вводи `trust-vendor=1`, не кэшируй verdict по HEAD,
mtime или composer.lock. Downloads cache и installed vendor имеют разные guarantees.

Проверь source/vendor mutation, добавление/удаление файла, package composer/lock/platform/image
изменения, autoload drift, missing/partial install, symlink/hardlink и crash до записи manifest.
Между подготовкой и child execution не допускай незаметной смены проверяемых inputs.
Полная fresh verification остаётся comparator и обязательной там, где этого требует outcome.
Если правильная invalidation дороже экономии, не внедряй cache; отчёт с этим выводом допустим.

## O4. Применить результат к контрольным этапам и CI

Только после доказанного selection/setup обнови вызывающие gate/CI пути. Сохрани required
outcomes, job names/статусы либо явно совместимую их миграцию, fail-closed aggregator и
negative checks. Учти, что local `--full` и CI сейчас не эквивалентны, а docs paths-ignore
и impact classifier различаются. Не отключай глобальные проверки лишь потому, что они дорогие.

Сравни старый и новый выбор на representative diffs. Глобальная инфраструктурная правка
может законно требовать широкий scope; ускорять надо setup, а не объявлять её локальной.
Документируй текущие команды и guards в Test_Strategy, обнови validation-map только при реальном
изменении CLI. Один integration checkpoint на собранный кандидат; не full после каждой правки.

## O5. Условно: DB templates и параллелизм

Выполняй только если предыдущий профиль оставляет это доминирующим расходом. Допустимо
закрыть как `not justified` с измерениями, не внедряя сложность ради полноты списка.
PG roles глобальны: отдельные database names недостаточны. Не снимай heavy/advisory/vendor
locks ради скорости. Для параллелизма нужны отдельные clusters/vendor snapshots либо доказанная
эквивалентная изоляция, resource caps и cleanup. Worktree сам по себе не снимает общий git lock.

DB templates требуют равенства schema/functions/triggers/RLS/grants/extensions/fixtures и
отсутствия чужих rows/connections. Отдельная fresh clean-install проверка сохраняется.
Запрещены dev DB, общий mutable test schema, SQLite вместо проверяемой PostgreSQL семантики,
скрытый retry flaky и автоматическое снятие safety guards.

## Результат и приёмка

Поставляй небольшие проверяемые изменения. После обычных scoped checks переходи дальше;
повторяй их только при изменении inputs, ошибке или новом риске. Для harness/selector изменения
нужны содержательные regression/negative tests, поскольку ошибка создаёт ложное доказательство.
Full/image/release и остановленный F1 не запускать в рамках этого поручения. Недоступную
обязательную широкую qualification запиши отдельно, не называя локальный результат release-ready.

Итоговый `implementation-results.md` в этой папке должен содержать:

1. Baseline/candidate, diff, environment, реализованные O-пакеты и обоснованно отложенные.
2. Точные команды/selectors и каждый cold/warm sample, полный wall и spans. Сопоставимые
   cases/guarantees; диапазон/медиана, без p95 на трёх samples и непроверенного обещания ускорения CI.
3. Selection/invalidation/isolation/cleanup counterexamples и реальные исходы; raw evidence paths.
4. Новые рабочие команды, когда расширять scope, где остаются ограничения и какие проверки NOT_RUN.
5. Независимое review субагента и исправления findings; короткий список оставшихся рисков.

Успех — меньше лишней работы при сохранённых доказательствах и понятном выборе проверок.
Если ускорение конкретной оптимизации не подтвердилось, честно отклони её; не компенсируй это
снижением безопасности или сокрытием времени setup/очереди.
