# Этап 1: реализация tooling — 2026-10-30

**Завершён. К closure TARGET-ARCH можно переходить отдельным этапом 2.** Известных открытых
дефектов, делающих проверенные tooling outcomes недостоверными, нет. Сам closure, required CI,
full/image/release и остановленный F1 здесь не выполнялись и не возобновлялись.

**Дополнительное поручение владельца также выполнено:** воспроизводимые V3 measurements,
настоящий cross-owner comparator и строгий PHP parent vendor sync с прежним checksum после него.
В новой сопоставимой серии median batch **7,361 → 6,363 s**, ещё около 14% на той же Billing workload.
[Полный результат дополнения](followup-results.md), [независимое review](followup-review.md).
Ниже сохранены первоначальные результаты этапа 1; их версия measurement является исторической.

Для измеренной пары Billing application + integration общий setup сократил медиану полного wall
**11,331 → 6,824 s** (−4,507 s, около 40%). Это результат локальной последовательной workload,
не прогноз CI. Static-negative workload не ускорилась; её проверки сохранены полностью.

## Кандидат, окружение и границы

- Baseline HEAD: `099cd96a3579b17b1cf6eab65e2a46c87bcf130d`; исходное дерево было чистым.
  Упомянутая исходным аудитом dirty `.gitignore` на этом HEAD отсутствовала. `.gitignore` не менялась.
- Первоначальный кандидат — незакоммиченный tooling diff относительно этого HEAD. Список файлов и SHA256:
  [stage1-initial-source-identity.json](evidence/stage1-initial-source-identity.json).
  Текущий кандидат с дополнением: [source-identity.json](evidence/source-identity.json).
  Отдельный master plan/orch не создавался.
- Изменены существующие `suite`, `test`, `impact`, их локальные helpers/tests и передача timing env
  в Compose. `gate` и `.github/workflows/tests.yml` не менялись. Upstream-проекты, product modules,
  dependency pins/locks и схемы домена не менялись.
- Docker overlay2, host/tools UID:GID `1000:1000`, concurrency=1. Tools image
  `sha256:99df309a6f8a23c2e23ae80e54adceededafe33f2e2dd9274b8acc3c3102457c`;
  PG image `sha256:f1447071e6c8449dcf4056aa0994c81d3566ce5ee232de36b04dc25696a116dd`.
  Остальные выбранные environment/lock fingerprints: [environment.json](evidence/environment.json).
  Образы только использовались: builds/image acceptance не запускались.
- Native `plans/` — symlink вне Git worktree. `plans/ACTIVE.md` и validation-map обновлены по месту;
  их отсутствие в `git diff` корневого репозитория не означает отсутствия изменений.

## Что реализовано и что отложено

| Пакет | Результат |
|---|---|
| O0 | Append-only monotonic start/end spans с parent IDs, wall coordinates, exit/outcome/stop reason. Heavy/vendor/advisory wait, images/PG, vendor sync/check/hash/install/autoload, discovery, DB/provision/migrate, child assertions, trace/hash, storage/Compose cleanup. PHP failure и shell signals сохраняются; unmatched starts после SIGKILL означают incomplete. Данные command argv/env/exception text в timing не пишутся. |
| O0 preflight | Images, missing vendor, lock marker drift, mismatch installed metadata/lock, partial vendor, выбранный UID и host permissions видны до PG. Missing vendor/marker сообщает предстоящий install; mismatch требует явного dependency setup. Heavy wait ограничен 60 s по умолчанию, настраивается `EDUFY_HEAVY_LOCK_TIMEOUT`; expiry=75, чужой holder не трогается. Container write access окончательно проверяет setup/runner. |
| O1 | Opt-in `impact --shadow --scope=task|pr|qualification`. Task включает dirty/untracked; PR использует immutable Git blobs обеих ревизий. Union reverse local Composer/declared dependencies, fixture-owner и HTTP/event/contract consumers. Показаны paths/reasons/edges/modules/services/contours/limitations. Старые outputs и broad gate/CI остаются authoritative. |
| O2 | `suite --batch <json>` для 1..16 module tuples. Один project/PG lifecycle, последовательные свежие children, отдельные IDs/DB/storage и JSON на tuple. Setup app/fixture service union выполняется один раз; каждый child сохраняет свежий vendor preflight. Общий результат fail-closed, сигналы прекращают серию, cleanup failure больше не маскируется успехом. |
| O2 precise owners | Отложено. Outer setup сохраняет прежний service union (`commerce` + `identity platform` в benchmark). Child использует настоящий `filteredOwnerBoundaryTests`. Новый bootstrap/discovery protocol ради owner narrowing не вводился: batch уже дал пользу без риска цикла discovery/vendor. |
| O3 | Не внедрён. В batch суммарный child vendor hashing 0,031–0,045 s; сохранённые sync/check дают около 2 s, но cache потребовал бы нового snapshot/invalidation proof. На этой workload fresh verification сохраняется, verdict cache/trust-vendor отсутствует. |
| O4 | Обновлены команды/guards в Test_Strategy и validation-map. Runtime/CI adoption shadow selection отложен: не доказано право сужать обязательные outcomes. Required jobs/statuses/negative checks сохранены. |
| O5 | Not justified. Измеренный assertions child вместе с module migrations — около 1,3–1,6 s на пару; PG readiness около 1,7 s на project. Оснований для templates/parallel как доминирующей оставшейся оптимизации нет. Locks, роли и fresh DB не ослаблены. |

Один интегратор менял общие test/suite/Compose paths. Субагенты независимо исследовали
selection/setup, реализовали изолированные selector/test файлы и провели итоговое review.

## Метод измерений и точные commands

Все samples последовательные. На попытку лимит 120 s (TERM на 115 s + 5 s на завершение),
experiment budget ограничен 15 min; ни одного timeout не было. Сумма внешнего времени всех
24 timing samples — около 208 s. Ограничение не увеличивалось после отказа.

`cold-project-warm-host` означает первый sample с новым Compose project/container и свежей
tmpfs PG; общие host page caches, image layers и Composer downloads не очищались. Это не
machine-cold benchmark. `warm-1/2` — следующие попытки с теми же host caches; project/PG также
новые. У serial свой project на каждый tuple, у batch — один на пару: это предмет сравнения.

Точные argv, root wall и terminal exit каждого sample находятся в `evidence/<variant>-<workload>-N.json`;
полный stdout/stderr — рядом в `.log`, spans — `.timing.jsonl`.
[timing-summary.json](evidence/timing-summary.json) содержит все samples и inclusive spans.
Их нельзя складывать между разными именами: parent включает child, а durations могут перекрываться.
Внешний wall измерен Python monotonic clock вокруг всей команды, включая startup и cleanup.

Основные команды:

```bash
python3 audits/2026-10-30-validation-performance/benchmark.py o0-cleanup static
python3 audits/2026-10-30-validation-performance/benchmark.py prepared pgsql
python3 audits/2026-10-30-validation-performance/benchmark.py comparator serial
python3 audits/2026-10-30-validation-performance/benchmark.py candidate batch
python3 audits/2026-10-30-validation-performance/benchmark.py candidate static
python3 audits/2026-10-30-validation-performance/summarize.py
```

Это audit measurement scripts, запускающие существующие команды; собственного test runner нет.
Команды выше документируют исторические запуски; текущий V3 repeat/compare CLI показан в
[дополнении](followup-results.md#как-повторить-и-что-осталось).
Повтор требует нового variant имени, чтобы не перезаписать evidence.
`static` = существующий `tools/tests/workspace-negatives.sh` в pinned tools image с heavy admission;
`pgsql` = `tools/bin/suite commerce Billing application --filter=BillingReadWireTest`;
`serial` = тот же selector отдельно в application и integration;
`batch` = [billing-batch.json](billing-batch.json) с теми же двумя tuples.

| Variant/workload | Cold s | Warm-1 s | Warm-2 s | Исход всех трёх |
|---|---:|---:|---:|---|
| o0/static, initial diagnostic | 9,939 | 0,114 | 0,114 | 0 / 1 / 1; первый 28 PASS, затем network allocation refusal до тестов |
| o0-cleanup/static, сопоставимый baseline | 10,081 | 9,481 | 9,578 | exit 0; каждый 28 PASS |
| o0/pgsql, bad start | 24,002 | 4,771 | 4,571 | exit 2; каждый vendor refusal, tests не выполнены |
| prepared/pgsql, зависимости восстановлены | 5,421 | 5,371 | 5,773 | exit 0; каждый 12 tests / 40 assertions |
| serial/serial, предварительный профиль | 11,633 | 11,081 | 11,082 | exit 0; каждый 24 tests / 80 assertions |
| comparator/serial, с test-ID comparator | 11,130 | 11,532 | 11,331 | exit 0; каждый 24 tests / 80 assertions |
| candidate/batch | 6,723 | 6,824 | 6,876 | exit 0; каждый 24 tests / 80 assertions |
| candidate/static | 10,580 | 9,830 | 9,930 | exit 0; каждый 28 PASS |

Для сравнения пары: serial range 11,130–11,532 s / median 11,331; batch range 6,723–6,876 /
median 6,824. Static median 9,578 → 9,930 s: ускорение не подтверждено, static suite не сужалась.
p95 по трём samples не вычислялся. Предварительная serial серия предшествовала добавлению
хэша test IDs в итоговый JSON; приёмочное сравнение использует только `comparator` ↔ `candidate`.
Последующая правка форматирования и дополнительный image-inspect span не меняют workload;
финальный адресный checkpoint и zero-selection negative проверены после этих изменений.

Inclusive spans для медианных samples (serial — сумма двух последовательных invocations):

| Span | Serial s | Batch s |
|---|---:|---:|
| heavy admission | 0,034 | 0,017 |
| vendor sync | 1,948 | 1,024 |
| vendor checksum check | 1,954 | 1,008 |
| PG readiness | 3,473 | 1,759 |
| container + runner/test children | 2,809 | 2,398 |
| assertions child, включая framework/migrations | 1,564 | 1,386 |
| child vendor preflight / вложенный hashing | 0,054 / 0,045 | 0,047 / 0,039 |
| framework fixture discovery | 0,355 | 0,181 |
| trace, включая digest | 0,023 | 0,023 |
| Compose cleanup | 0,574 | 0,278 |

Это отдельные inclusive интервалы, а не аддитивный breakdown. Framework duration — не чистое
assertion CPU time; migrations в приложении входят в child, не выдаются за отдельное измерение.

## Плохие старты и восстановление

Первый static measurement wrapper не удалял сеть после `compose run`. Docker исчерпал
доступный pool на следующих попытках. Ошибка wrapper исправлена, удалена только его собственная
сеть; failed samples оставлены. Чужие networks, caches/volumes, Docker endpoint и permissions
дерева не менялись. Сопоставимая static серия включает cleanup в wall.

PG baseline обнаружил устаревшую metadata `vlucas/phpdotenv`: installed dist URL отличался от
текущего lock при одинаковой версии. Strict inner freshness guard правильно отказал.
Добавлен ранний metadata preflight; гарантия сравнения dist не ослаблена. Для успешного
comparator vendor commerce заново установлен из существующего lock (134 installs, без update/pins).
Исходный ignored vendor сохранён для обратимости в `storage/hybrid/stage1-commerce-vendor-original/`.
Отказы и последующие успешные samples не смешиваются в speedup. Остальные vendors глобально
не переустанавливались: иной выбранный app может потребовать явного dependency setup.

## Корректность, независимое review и evidence

Все три pair samples совпадают после нормализации только run resources/time:
хэш PHPUnit test IDs (включая datasets), counts/assertions/outcomes/files/deferred,
module closure/providers/application composition/drivers, DB login/schema/search_path/migrations
и source input digest. `summarize.py` сравнивает JSON и сохраняет canonical results рядом с raw
samples; [equivalence](evidence/timing-summary.json) = true для 6/6 tuples.
Application и integration сохранены отдельно (narrowed Billing closure против всего commerce app).

| Риск / команда | Реальный исход и evidence |
|---|---|
| `php tools/tests/impact-shadow.php` | 32 PASS: implementation-only reverse consumer, removed local/fixture/event edges, same-service fixtures/ports, module move, shared/unknown path, stale generated graph, native ledger append/old-row mutation, dirty/untracked, empty selection, immutable old head, malformed/missing/symlink topology. [Final raw](evidence/impact-shadow-final/), [independent log](evidence/review/impact-shadow.log). |
| `bash tools/tests/impact-native-ledger.sh` | 73 existing CLI negatives PASS; default outputs unchanged. [Raw](evidence/impact-native-ledger/). |
| `php tools/tests/harness-timing.php` | 54 PASS: monotonic nesting/overlap, failure/interrupt, no secrets, missing/deleted timing path не блокирует cleanup, fail-closed telemetry; isolated heavy lock timeout/reentry, holder остаётся жив. [Log](evidence/review/harness-timing.log). |
| `bash tools/tests/suite-batch.sh` | 32 PASS: all-tuples validation, exact multiline/equals filter, distinct IDs, unit/mixed modes, failure continuation, missing/invalid/mismatched/skipped/zero results, startup/cleanup failure и HUP/INT/TERM. [Log](evidence/review/suite-batch.log). |
| `bash tools/tests/suite-cleanup.sh` | 39 PASS; прежний single CLI и install/refusal/signal branches, cleanup failure fail-closed. [Integration log](evidence/integration-check.log). |
| `php tools/tests/suite-preflight.php` | 7 PASS: missing image/vendor, marker drift, stale/partial metadata и host write refusal. [Final log](evidence/suite-preflight-final.log). |
| `php tools/tests/owner-fixture-selection.php` | 31 PASS с настоящим PHPUnit 13.4.1: methods/datasets/lookahead/FQCN, ambiguous/broken/stale discovery и no-owner selection. [Integration log](evidence/integration-check.log). |
| `php tools/tests/test-vendor.php` | 33 PASS: source/vendor mutation/add/delete, package manifest/lock/autoload, partial/missing, symlink/hardlink/permissions, interrupted autoload marker и реальные CLI dispatch paths. Cache не вводился. [Integration log](evidence/integration-check.log). |
| `bash tools/tests/gate-vendor-freshness.sh` | 140 PASS; затронутый consumer vendor helper в gate сохраняет freshness/install outcomes. [Log](evidence/gate-vendor-freshness.log). |
| Реальный `suite --batch zero-selection-batch.json` | Expected aggregate exit 1; tuple exit 3/no-tests, не PASS. [Log](evidence/zero-selection.log), [batch JSON](evidence/zero-selection-batch.json), [timing](evidence/zero-selection.timing.jsonl). |
| Pinned tools checkpoint | Scoped Pint, owner discovery, vendor/timing/preflight/single/batch regressions — exit 0. [Commands](evidence/integration-check.command.json), [output](evidence/integration-check.log). |
| Cleanup реальных samples | Проверены 22 собственных project и 22 storage roots: containers/networks/storage отсутствуют. Данные tmpfs PG удалены с собственными проектами. [resource-cleanup.json](evidence/resource-cleanup.json). |

Независимое [implementation-review.md](implementation-review.md): четыре findings исправлены и
перепроверены — same-service edges; malformed dependency containers; teardown при отказе timing;
ложный failed timing успешного ledger/local dispatch. Открытых material findings нет.
Review не подменяет собой реальные PG comparator результаты интегратора.

## Рабочие команды, ограничения и переход

```bash
php tools/bin/impact <task-base-SHA> --shadow --scope=task
php tools/bin/impact <PR-base-SHA> <candidate-SHA> --shadow --scope=pr
tools/bin/suite commerce Billing application --filter=BillingReadWireTest
tools/bin/suite --batch audits/2026-10-30-validation-performance/billing-batch.json
```

Политика и guards: [Test_Strategy](../../docs/03_Dev/Test_Strategy.md),
[validation-map](../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md).
Shadow консультативен: undeclared/dynamic dependencies требуют ручного расширения до consumer
service; shared/topology/unknown — широкого scope. Contours и release obligations не сокращены.
Проверки одного tuple не заменяют service/ROLE/HOST outcomes на соответствующем checkpoint.

NOT_RUN в первоначальном объёме: full gate, whole-service sweep, fresh clean-install всех schemas, real cross-owner
batch role/provision equivalence, image/boot/release acceptance, required GitHub CI и F1.
Первоначальный comparator покрывал module owner-only PG; последующее дополнение подтвердило
реальную Marketplace K1/runtime + Billing owner-only пару, с указанными там ограничениями.
Shared fixture setup сохранён как прежний
service union, child owner/provision/oracle не менялись. CI adoption, точная outer owner preparation,
run-snapshot cache, templates/parallel остаются возможной последующей работой по отдельному профилю.

Эти ограничения не мешают использовать tooling для C0/C1. Для закрытия TARGET-ARCH по-прежнему
нужно отдельное разрешение этапа 2 и его C0–C3 evidence. Журнал START-HERE обновлён; этап 2 не начат.
