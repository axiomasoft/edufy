# Независимое review реализации этапа 1

2026-10-30. Исполнитель: отдельный субагент `independent_review`, не автор реализации.
Контракт: [IMPLEMENTATION-PROMPT.md](IMPLEMENTATION-PROMPT.md), AGENTS.md,
`quality:code-review`. Проверены diff и новые файлы harness, selection, vendor preflight,
batch, Compose environment и относящиеся regression tests. Docker, PostgreSQL, full,
image/release и CI reviewer не запускал; runtime comparator выполнял интегратор.

**Итог:** все четыре найденных дефекта исправлены и перепроверены. В проверенном tooling
scope открытых Blocker/Major не обнаружено. Это принятие адресных изменений этапа 1,
не closure TARGET-ARCH и не release qualification.

## Findings и исправления

| ID / severity | Триггер и последствие | Исправление и проверка |
|---|---|---|
| R1 — Major, resolved | Недоступный timing path во время cleanup: прежние `timingStart`/`timed` прекращали выполнение до teardown, оставляя ресурсы запуска. Воспроизведено callback-sentinel без Docker. | PHP instrumentation отмечает `timingFailed`, продолжает cleanup и отклоняет успешный verdict. Shell wrapper выполняет команду даже при ошибке записи telemetry; исходный ненулевой exit сохраняется. Новые cases проверяют missing/deleted timing directory, cleanup callback, shutdown и command failure. |
| R2 — Major, resolved | Shadow graph пропускал fixture/contract-port edges внутри одного сервиса. В topology с Journal/Clubs, без composer dependency, изменение Journal не достигало declared fixture consumer Clubs. | Убрано сравнение service identity: `owner:school` и `module:school:Clubs` — разные узлы. Два независимых CLI counterexamples проверяют fixture и contract-port edges, точный набор Clubs+Journal и baseline/candidate provenance. |
| R3 — Major, resolved | Скалярный `consumes`/`provides`/`extra.edufy` либо отсутствующие обязательные declarations превращались через nested defaults в отсутствие edges. Пример с malformed topology в обоих snapshots возвращал пустой граф вместо broad fallback. | Проверяются object/list shapes и обязательные selection inputs. CLI negatives фиксируют malformed и missing declarations в обоих committed snapshots, затем меняют implementation: результат обязан расширяться глобально. |
| R4 — Minor, resolved | Успешные `test ledger` и local-service dispatch выходили без установки timing outcome: root span ошибочно показывал `failed / abrupt-exit`. | Dispatch сохраняет exit и reason перед завершением. Настоящий `test ledger` независимо дал exit 0, violations 0 и `completed / ledger-exit`. Local dispatch проверен по исходнику; Docker local-service run reviewer не выполнял. |

## Независимые проверки финального кода

Все команды ниже выполнены reviewer отдельно от implementation tests интегратора.

| Команда | Исход | Evidence |
|---|---|---|
| `php tools/tests/harness-timing.php` | 54 PASS, exit 0 | [log](evidence/review/harness-timing.log) |
| `IMPACT_SHADOW_EVIDENCE_DIR=/tmp/edufy-independent-shadow-review-3 php tools/tests/impact-shadow.php` | 32 PASS, exit 0 | [log](evidence/review/impact-shadow.log), [raw commands](evidence/review/impact-shadow-raw/) |
| `bash tools/tests/suite-batch.sh` | 32 PASS, exit 0; Docker mock, временный lock | [log](evidence/review/suite-batch.log) |
| `EDUFY_TIMING_FILE=<temporary-file> php tools/bin/test ledger` | Exit 0, 724 ledger files, violations 0; root telemetry корректна | [log](evidence/review/ledger.log), [timing](evidence/review/ledger.timing.jsonl) |
| `git diff --check` | PASS, exit 0 | Проверено после исправлений |

Suite-batch negatives проверяют разные tuple IDs и exact multiline filters, один PG lifecycle,
failure первого tuple с продолжением следующего, missing/invalid/mismatched/zero/skipped results,
startup/cleanup failure, HUP/INT/TERM и валидацию всего batch до мутаций. Timing negatives
используют только временные locks; чужой holder остаётся жив и удерживает lock.

## Сохраняющиеся границы

Shadow остаётся advisory: существующие broad outputs и required gate/CI outcomes не сужены.
Недекларированные dynamic dependencies требуют расширения scope. Fixture vendor preparation
сохраняет service-union fallback; framework owner discovery и свежий child vendor preflight
не заменены regex или trust/cache verdict. Batch последователен; PHP/application state между
tuples не разделяется. DB templates и parallel не квалифицированы.

Проверка реальных PG test IDs/datasets, assertions, providers/owners/roles, полного wall и cleanup
относится к evidence интегратора в [implementation-results.md](implementation-results.md).
Full/image/release, required CI и остановленный F1 здесь **NOT_RUN**; reviewer не объявляет их
проверенными на основании mock или короткого PostgreSQL comparator.
