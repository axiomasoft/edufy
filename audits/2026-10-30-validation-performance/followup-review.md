# Независимое review продолжения этапа 1

2026-10-30. Reviewer — отдельный субагент `independent_review`, не автор PHP sync или
measurement реализации. Проверка продолжает [первое review](implementation-review.md)
после дополнительного разрешения владельца на tooling. Применён `quality:code-review`.

**Итог:** три материальных findings в новых прототипах исправлены и независимо
перепроверены. В принятом scope открытых Blocker/Major не обнаружено. PHP preparation
сохраняет прежний canonical checksum, а v3 measurement перестал принимать неполное
evidence как доказательство эквивалентности. Число tests не является оценкой ускорения.

## Findings и исправления

| ID / severity | Воспроизведение и риск | Исправление / проверка |
|---|---|---|
| F1 — Major, resolved | Strict sync возвращал install-needed `2` для dangling `vendor/composer/installed.json` symlink и для внешнего linked `vendor/composer` с отсутствующей metadata. Тем самым установка разрешалась до link guard. Оба случая воспроизведены на временных каталогах без запуска Composer. | Composer directory, optional installed.json/autoload.php, marker и lock проверяются до install-needed branch. Новые negatives, включая отсутствующий marker, требуют `error1`, отсутствие callback и сохранность внешнего inode/vendor snapshots. Полный независимый suite: 57 PASS, 0 FAIL. |
| F2 — Major, resolved | Новый v2 generic comparator принимал producer result без `trace` и с одинаковым некорректным run ID всех tuples: benchmark exit 0, comparison valid, errors пусты. Нормализация удаляла resource identity до её проверки. | v3 требует complete contour-specific trace: revision, input digest, discovery/providers/composition, непустой digest test IDs/datasets, run-owned storage/PG endpoint/login/schema/migrations. Проверяется связь result ID с timing execution, уникальность ресурсов и полное capture evidence перед нормализацией. Producer faults `no-trace`, duplicate-run и empty-ids отклоняются. |
| F3 — Major, resolved | V2 scoped fingerprint не менялся при изменении source явно объявленного Identity fixture owner; app/provider/private dependencies также покрывались не полностью. UID/GID записывались без сравнения runtime, actual image IDs отсутствовали. Это допускало ложное утверждение одинаковых входов. | V3 собирает conservative service/owner/runtime-app closure, service modules и app inputs, shared/private path sources, contracts/metadata, tools/testing и measurement code. Linked manifest/source inputs отклоняются. Actual tools/PG image IDs и UID/GID фиксируются до/после, проверяются между вариантами; уже resolved Compose tools.user должен совпадать с записанным UID:GID. Неполные v2 manifests сохранены как diagnostic only. |

Для F3 дополнительно проверены add/delete и owner/app/private-source mutations, fingerprints
measurement code, неверный image ID, missing PG identity, UID/GID defaults и заданные caller
values. Финальный resolved-user guard проверяется blackbox negative: несовпадение пользователя
отклоняется после Compose config query, до image inspect. Секретное поле fixture config не
попадает в сохранённую runtime identity.

## Финальные независимые проверки

| Команда / проверка | Исход | Evidence |
|---|---|---|
| `php tools/tests/suite-vendor.php` | 57 PASS, 0 FAIL, exit 0; no skips | [log](evidence/followup-review/suite-vendor.log) |
| `python3 tools/tests/validation-measurement.py` | 15 unittest cases PASS, exit 0; финальный запуск после resolved-user guard — 13,039 s | [log](evidence/followup-review/validation-measurement.log) |
| `result_errors` над четырьмя сохранёнными real cross-owner serial/batch JSON | Каждый вернул `[]` с expected commerce schema/contour | [cross-owner evidence](evidence/followup-cross-equivalence.json) |
| `git diff --check` | PASS | Проверено после исправлений |

Vendor tests используют временные vendors и неизменённый host `vendorCheck`/rsync comparator.
Measurement tests используют временный canonical CLI double и mocked image queries: Docker,
Composer install и shared vendors reviewer не запускал. Test producer faults вводятся до
canonical capture, без подделки artifact hash manifests.

Сохранение guarantees проверено также чтением final call path: strict preparation включена
только в suite sync; старый `vendorCheck` остаётся после подготовки, child vendor preflight
остаётся свежим. Typed `VendorSetupRequired` разрешает только существующую явную установку
при соответствующем package manifest drift; missing lock — error1. Нет trust-vendor, installed
vendor/verdict cache, новых dependency pins или изменений gate/CI/upstream.

## Cross-owner scope и границы qualification

Reviewer проверил исходник выбранного Marketplace K1 case: он действительно утверждает
`commerce_runtime` session LOGIN, отсутствие Identity ORM и SQLSTATE `23503`; beforeEach
переключает OwnerRuntimeFixture, afterEach восстанавливает соединение. Billing case проверяет
собственную Commerce schema. Проверка сохранённых результатов показывает одинаковые
normalized outputs serial/batch: Marketplace — 1 case / 4 assertions, затем Billing —
1 case / 2 assertions; четыре разные run ID и удалённые storage roots.

Реальные PostgreSQL команды и resource cleanup выполнял интегратор. Application trace фиксирует
начальное `edufy_baseline` соединение; runtime роль доказывает assertion самого K1 case.
Schema observation покрывает table-bearing schemas, а не все empty namespaces, grants/RLS
или исчерпывающую role isolation. Такой scope не расширяется совпадением JSON.

Последние performance серии и их before/after medians принадлежат evidence интегратора в
[implementation-results.md](implementation-results.md). Review не присваивает diagnostic v2
данным квалификацию v3 и не обещает speedup CI. Final resolved-user guard не меняет формат
identity; для уже снятой before серии canonical Compose bytes и соответствие интерполяции
UID/GID отдельно проверены интегратором. Новые equivalence выводы используют v3 inputs/runtime
и сохранённые canonical outputs, без чтения ignored storage при построении отчёта.

Full/image/release, required GitHub CI и остановленный F1 здесь **NOT_RUN**. Этап 2 данным
review не запускается и TARGET-ARCH не объявляется закрытым.

## Финальная сверка отчёта

Дополнительно прочитаны [followup-results.md](followup-results.md), final V3 comparison,
cross-owner comparison и cleanup evidence; новые tests/Docker не запускались. Числа отчёта
совпадают с raw: median serial 12,043 → 9,730 s, batch 7,361 → 6,363 s; три comparisons valid,
9/9 пар эквивалентны. Отдельная cross-owner correctness пара — 10,331 / 6,714 s; обещания
статистического speedup по одной паре нет. Cleanup JSON подтверждает отсутствие ресурсов у
64 suite и 3 auxiliary projects, remaining run storage пуст. Существенных неточностей или
завышения qualification scope в итоговом отчёте не обнаружено.
