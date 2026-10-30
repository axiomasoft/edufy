# Edufy: сохранённые измерения проверок и пробелы данных

Дата анализа: **2026-10-30**. Режим: чтение существующих артефактов и проектирование измерений.
Новые tests/gate/Docker/Composer процессы не запускались. Пакетные репозитории в этот анализ не входят.
Ни текущая скорость `d430cf820`, ни ускорение будущей правки здесь не объявляются измеренными.

## Что именно означает время

- **Script elapsed** в отчёте 21 октября: интервал `proc_open` → `proc_close` внутри уже запущенного
  контейнера; включает setup скрипта, исключает Docker startup. Один before/after sample на скрипт.
- **Runner window** в JSON: `trace.window.finished - started`. [tools/bin/test](../../tools/bin/test)
  начинает часы на входе CLI, заканчивает в начале `collectTrace`; окно включает подготовку runner
  и запуск тестов, но не запуск внешнего контейнера, не весь сбор trace/receipt и не cleanup.
- **Test duration** — строка `Duration` Pest/PHPUnit, другой интервал. Разность с runner window
  не называется ни «Docker overhead», ни чистым DB setup без отдельного измерения фаз.
- **Полный wall time** команды gate/suite от shell до cleanup для выбранных samples не сохранён.
  По timestamp имени файла, длительности сессии агента или числу тестов он не восстанавливается.

Время JSON вычислено повторно из сохранённых чисел; это пересчёт артефакта, не новый benchmark.
`trace.revision=null` сохраняется как неизвестный revision; commit из соседнего README не присваивается receipt.
Дата таблицы — UTC, если получена из trace; имя каталога `20261028` может соответствовать вечеру 27-го UTC.

## 12 репрезентативных samples

Команды C1–C7 ниже — ссылки на точные сохранённые invocation/filter, а не сокращённые задания для запуска.
PASS/FAIL в таблице — исторический исход конкретного sample, не текущий verdict проекта.

| № | Команда / дата / revision | Измерение | Количество и исход | Источник |
|---|---|---|---|---|
| 1 | C1 `ci-negatives.sh`; 2026-10-21; base `7d63f385e357c0d4517552fcbbd7e2d2f02b262f` | Script **103.055 → 98.354 s** | 56 → 56 PASS, exit 0/0 | [Парный отчёт](../target-architecture/tooling-efficiency.md) |
| 2 | C1 `workspace-negatives.sh`; тот же base/date | Script **76.608 → 21.160 s** | 26 → 26 PASS, exit 0/0 | [Парный отчёт](../target-architecture/tooling-efficiency.md) |
| 3 | C1 `contracts-negatives.sh`; тот же base/date | Script **55.356 → 48.373 s** | 88 → 88 PASS, exit 0/0; copier не менялся | [Парный отчёт](../target-architecture/tooling-efficiency.md) |
| 4 | C2 matched copy workload; тот же base/date | Setup **58.298 → 6.869 s**; first 2.266→1.186; median 2.240→0.231 | 26 копий; discovery 208→8; 5893 entries в обоих inventories | [Fixture setup](../target-architecture/tooling-efficiency.md) |
| 5 | C3 первый Billing filter; 2026-10-27 17:31 UTC; `38f7284d6ca016f61368ed7e3f7db55c802e436d` | Runner **10.088 s** | 29 tests: 28 passed, 1 failed; 135 assertions | [JSON](../target-architecture/p410-u1-billing-20261027/s213100707876.json) |
| 6 | C3 только `BillingReadWireTest`; 2026-10-27 17:32 UTC; тот же revision | Runner **3.198 s** | 12 passed; 45 assertions | [JSON](../target-architecture/p410-u1-billing-20261027/s213153710740.json) |
| 7 | C3 regression filter; 2026-10-27 17:32 UTC; тот же revision | Runner **13.665 s** | 31 passed; 227 assertions | [JSON](../target-architecture/p410-u1-billing-20261027/s213212713108.json) |
| 8 | C4 Contingent, до autoload fix; 2026-10-27 21:58 UTC; revision **null** | Runner **10.494 s**; test **4.44 s** | 2 errors, 4 assertions, runner_exit=2 | [JSON](../target-architecture/p48-wire-proof-20261028/focused-ready.json), [log](../target-architecture/p48-wire-proof-20261028/focused-ready.log) |
| 9 | C4 Contingent, после autoload fix; 2026-10-27 21:59 UTC; revision **null** | Runner **13.129 s**; test **7.87 s** | 2 passed, 131 assertions | [JSON](../target-architecture/p48-wire-proof-20261028/focused-autoload.json), [log](../target-architecture/p48-wire-proof-20261028/focused-autoload.log) |
| 10 | C5 AiCore stale mirror attempt; 2026-10-27 21:24 UTC; revision **null** | Runner **5.667 s** | tests=0, status failed, exit=1; 88 discovered ≠ executed | [JSON](../target-architecture/p49-ai-compat-20261028/ai-scoped-tests.json), [причина](../target-architecture/p49-ai-compat-20261028/report.md) |
| 11 | C6 AiCore synced filter; 2026-10-27 21:25 UTC; revision **null** | Runner **16.020 s**; report называет test 11.97 s | 8 passed, 85 assertions; raw test log рядом не найден | [JSON](../target-architecture/p49-ai-compat-20261028/ai-synced-tests.json), [report/точная команда](../target-architecture/p49-ai-compat-20261028/report.md) |
| 12 | C7 gate19 `g1025534029683`; 2026-10-29; tip остановки `d430cf820` | **Elapsed unknown** | Прерван владельцем на suites-ai; полного PASS нет; это не test failure/timeout | [FAST-LANE, остановка](../../plans/2026.10.19-№1-TARGET-ARCH/FAST-LANE.md) |

### Точные команды и пределы их восстановления

- **C1:** сохранён wrapper `EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 docker compose -f docker/compose.tools.yaml run
  --rm --no-deps -T --entrypoint php tools`; ephemeral harness на stdin измерял
  `proc_open(['bash', '-x', 'tools/tests/<name>.sh'])` → `proc_close`. Имена — строки 1–3 таблицы.
  Image `sha256:fa3180ba8bddc2867fa4061292acef0049ceb9311c2166c82ee55e7d5c12f45c`, PHP8.5.8,
  rootless UID/GID0:0, `/tmp` tmpfs; `COMPOSER_NEGATIVE=0` не менялся. Harness stdin целиком не сохранён.
- **C2:** exact traced expression `d=$(workspace_copy)` с `PS4='+$EPOCHREALTIME '; set -x`, 26 повторов
  на кандидат, включая удаление предыдущей копии. Полная shell invocation не сохранена.
- **C3:** [report.json, checks](../target-architecture/p410-u1-billing-20261027/report.json) хранит:
  `tools/bin/suite commerce Billing application --filter='BillingReadWireTest|BijectionRepairWireTest|CreditUnitsWireTest'`;
  затем `tools/bin/suite commerce Billing application --filter='BillingReadWireTest'`;
  затем `tools/bin/suite commerce Billing application --filter='SchoolCreditReadWireTest|ReserveWireTest|WireDurabilityTest|ReservationRollbackTest'`.
- **C4:** [README, successful command](../target-architecture/p48-wire-proof-20261028/README.md) хранит полный
  `env DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p48wire_eeecbcc1
  docker compose -f docker/compose.tools.yaml -p edufy-p48wire-eeecbcc1 --profile db run --rm test module Contingent
  --suite integration --filter=SanctionOwnerDeliveryTest --out=/app/audits/target-architecture/p48-wire-proof-20261028/focused-autoload.json`.
  Для неуспешного `focused-ready` полный первоначальный argv не сохранён; target/suite/files устанавливает JSON.
- **C5:** первоначальный exact argv не сохранён; JSON устанавливает module AiCore / integration / run p49aicompat8263.
  Не подменять его успешным filter C6: report прямо говорит, что ранее прошедший case не повторяли.
- **C6:** полный command и восемь точных test-method selectors сохранены в
  [report.md, successful scoped commands](../target-architecture/p49-ai-compat-20261028/report.md).
  Это `docker compose … test module AiCore --suite integration … --out=…/ai-synced-tests.json`.
- **C7:** исторически указан `tools/bin/gate --full`; точные base/env/argv gate19 не найдены.
  `storage/hybrid/gate/` и `storage/hybrid/suite/` при этой проверке не содержат исходных run directories;
  отсутствующий log нельзя заменить оценкой продолжительности из номера gate.

## Что показали ошибки запуска и повторная работа

1. [Contingent startup history](../target-architecture/p48-wire-proof-20261028/README.md) и его raw logs
   сохраняют четыре разных причины: missing ledger registration; rootless UID1000 не пишет vendor;
   отсутствующий Moderation vendor; `EventRegistry` загружен до owner autoloader.
   Samples 8/9 — исправление корректности, **не ускорение**: успешные тесты выполняют больше assertions.
2. [vendor-sync.txt](../target-architecture/p48-reconcile-20261028/vendor-sync.txt) содержит конкретный
   `file_put_contents(.../vendor/composer/autoload_psr4.php): Permission denied`.
   [setup-output.txt](../target-architecture/p410-wire-proof-20261028/setup-output.txt) отдельно фиксирует
   unwritable тестовый файл и `vendor/pest-plugins.json`; rootless retry завершился `vendor synced`.
   Длительность этих failed startup не сохранена: стоимость известна как лишняя попытка, не как число секунд.
3. Samples 10/11 подтверждают failed runner window и последующий успешный scope; причину stale Composer mirror
   описывает report. Это полезный кандидат для дешёвого readiness check, но не доказанная экономия cache.
4. В [Billing report](../target-architecture/p410-u1-billing-20261027/report.json) после исправления fixture
   повторили только 12 read-cases, сохранив прежние 17 green; вместе с 31 regression получилось 60 distinct cases.
   Нельзя складывать 29+12+31 как 72 независимых успешно проверенных сценария.
5. FAST-LANE фиксирует gate16 government/moderation, gate17 notifications и gate18 platform fixes.
   Это product/fixture/transaction причины, не измеренный «медленный Docker». Gate19 остановлен;
   доля повторной статической подготовки и суммарная потеря времени по этим gate неизвестны.

## OOM, timeout и cache: факт против предположения

- В проверенных target-architecture logs не найден raw `Allowed memory size`/`OOMKilled=true`.
  Сохранённый [docker recovery commands.log](../../storage/hybrid/docker-test-network-recovery/rounds/20261018T090159Z/logs/commands.log)
  содержит `edufy-pint_tools` exit137 **при OOMKilled=false**. Exit137 сам по себе не доказывает OOM.
- [gate source](../../tools/bin/gate) комментирует прежнее зависание «3 h» и экономию «~5 s» на container start;
  это комментарии, не парные trace-измерения. Его timeout defaults 1800/3600 s — лимиты, не elapsed.
  Test output `PASS … exit124 retained` проверяет обработку timeout, не реальную длительность зависания.
- Измеренный historical cache/copy эффект есть только у C2 и workspace-negative C1: 26 одинаковых копий,
  одинаковый inventory, seed ограничен disposable invocation. У contracts-negative copier не менялся,
  поэтому 55.356→48.373 s нельзя приписать оптимизации. Отчёт 21.10 не доказывает эффект на текущем HEAD.
- Нет замеров cold/warm vendor sync, package discovery, owner server start, migration/setup и receipt collection
  по отдельности; «кэш всё ускорит» не является установленным выводом.

## Будущий ограниченный эксперимент — NOT_RUN

1. После отдельного перехода к реализации выбрать **один Edufy hotspot** и фиксированный HEAD/dirty-diff,
   tools image, PHP, DB, input/case identities, filters, cache mode и concurrency=1; не менять scope ради времени.
2. Инструментировать shell wall (включая cleanup), container readiness, vendor-sync/autoload, discovery,
   DB prepare/migrate, owner bootstrap, test body, trace/receipt. Сохранить exit/счётчики отдельно от duration.
3. Начать с одной static-negative workload и одного существующего короткого scoped DB filter через
   `tools/bin/test`/`tools/bin/suite`; `_test` DB и права на vendor проверить до тяжёлой подготовки.
   Не запускать full gate, image/release или широкую матрицу ради benchmark.
4. Одна cold и две warm попытки исходного варианта, затем столько же только при конкретной правке hotspot;
   лимит 120 s на попытку, суммарно до 15 минут. Timeout — диагностический исход, не повод увеличить лимит.
   При startup failure остановить сравнение, исправить причину и заново определить сопоставимые inputs.
5. Сравнивать одинаковые cases/assertions/diagnostic invariants и изоляцию; отчёт — каждый sample, диапазон
   и медиана warm. Не публиковать p95 по трём значениям и не вычитать независимый copy benchmark из suite.
6. Результат принимается только при сохранении проверяемого поведения и измеренном снижении выбранной фазы
   и полного wall. До этого проценты ускорения и прогноз общей скорости программы остаются неизвестными.
