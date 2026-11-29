---
id: T46
slug: final-recovery-and-release-qualification
wave: 13
kind: qualification
depends_on: [T45]
specs: [S00, S18]
audits: [TX, WIRE, OUT, DB, OPS, BOUND, CTX, FILES, DEV, CRM, NEW]
evidence: plan/core-ench/evidence/T46.json
log_dir: storage/hybrid/modernization/T46
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra, gemini-4-neon]
---

# T46: Финальная аварийная, производительная и релизная квалификация всего ядра (`F01..F15` + 8 бенчмарков + full/image/release gates)

## 1. Цель и наблюдаемый дефект

Собрать исчерпывающий, воспроизводимый и защищённый от подмены пакет финальной квалификации всего модернизированного ядра Edufy (`T01..T45`) в `plan/core-ench/evidence/final-qualification.json` и `plan/core-ench/evidence/T46.json`, подтвердив прохождение:
1. Целостности плана и всех 45 предшествующих квитанций (`T01..T45`).
2. Всех архитектурных, контрактных, документационных и статических gates (`workspace check`, `contracts check`, `docs-check`, `static-arch/run.php`, `gate`).
3. Всех 15 аварийных и конкурентных сценариев `F01..F15` из `plan/core-ench/acceptance-matrix.md`.
4. Всех 8 воспроизводимых бенчмарков производительности из `T44` (`tools/bin/core-benchmark run --all`).
5. Образного и релизного checkpoint (`tools/bin/image`, attestations SBOM + SLSA Provenance, `release-acceptance.sh`, `release-admit`).

Наблюдаемый дефект/риск до `T46` (ревизия `6503d7ba675645364dd5475f927e4c42a0a94125`):
- Локальные зелёные прогоны отдельных задач `T01..T45` не дают единого сквозного доказательства на финальном `candidate_commit` после всех 12 волн.
- Кроме того, в `plan/core-ench/acceptance-matrix.md:9-19` несколько команд-ориентиров записаны с устаревшим именем сьюта `feature` (`tools/bin/suite public Showcase integration ...` и др.) и сокращением `php tools/bin/test service student --suite component`, тогда как фактический CLI `tools/bin/suite:39` принимает строго `unit|application|integration` (возвращая `exit 64` на `feature`). В рамках `T46` необходимо выполнить все 15 сценариев точными валидными CLI-командами и синхронизировать таблицу `plan/core-ench/acceptance-matrix.md` с фактически проверенными командами и итоговым вердиктом.

## 2. Предусловия и обязательное чтение

### Предусловия
- Все 45 предшествующих задач (`T01`..`T45`) завершены; каждый файл `plan/core-ench/evidence/T01.json` .. `plan/core-ench/evidence/T45.json` существует и имеет `"status": "done"`.
- Рабочее дерево на старте `T46` чистое (`git status --porcelain` пуст), чтобы `candidate_commit` был однозначно воспроизводим.
- Доступна полная тестовая инфраструктура: disposable PostgreSQL 16 (`pgsql:5432`), Redis 7, Docker Engine + BuildKit (для `F08`, `F09`, `F10`, `F13`, `storage_init_parallel` и Этапа 5). При отсутствии обязательной инфраструктуры квалификация **НЕ маскируется под `pass`/`skipped`**, а завершается с `"verdict": "blocked"` и `"status": "blocked"` (`S18` §2.2).

### Обязательное чтение перед выполнением
1. `plan/core-ench/specs/S00-execution-contract.md` (§1, §2, §3, §5 — формат `plan/core-ench/evidence/T46.json` и запрет `skipped` как `pass`).
2. `plan/core-ench/specs/S18-qualification.md` (§2.1–§2.4 и §3 — 5-этапный протокол эскалации, Zero-Tolerance Rule, Defect Routing Protocol, точная JSON-схема `plan/core-ench/evidence/final-qualification.json`).
3. `plan/core-ench/acceptance-matrix.md` (все 15 сценариев `F01..F15` и 8 бенчмарков).
4. `plan/core-ench/execution.json` и `plan/core-ench/write-scopes.json` (`read_scope` задачи `T46`, для сверки владельцев задач при маршрутизации дефектов).
5. `docs/development/testing/suites.md` (правила scoped -> full/image/release checkpoints и запрет `skipped`/`no-tests` без явного обоснования).

## 3. Строгий `write_scope` и границы

Список файлов скопирован 1-в-1 из `plan/core-ench/write-scopes.json` для `T46` (`kind: qualification`, `uses_gen_set: false`):

### Разрешено модифицировать (`modify`)
- `plan/core-ench/acceptance-matrix.md`

### Разрешено создать (`create`)
- `plan/core-ench/evidence/final-qualification.json`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T46.json`

### Дополнительное чтение (`read_scope`)
- `plan/core-ench/execution.json`
- `plan/core-ench/write-scopes.json`

### Не трогать / Out-of-Scope
- **АБСОЛЮТНЫЙ ЗАПРЕТ НА AD-HOC ФИКСЫ (`S18` §2.3):** категорически запрещено изменять любой файл в `packages/`, `modules/`, `apps/`, `contracts/`, `docker/`, `tools/`, `architecture/`, `scripts/`, `.github/`, `.ai/`, `.claude/`, `docs/`, а также любые сгенерированные файлы из `plan/core-ench/inventory/generated-files.json` и квитанции `plan/core-ench/evidence/T01.json` .. `plan/core-ench/evidence/T45.json`.
- При обнаружении **любого** дефекта на этапах 1–5 — НЕ чинить код внутри `T46`, а оформить запись в `defect_routing[]` (`plan/core-ench/evidence/final-qualification.json`), выставить `"verdict": "failed"` и `"status": "blocked"` в `plan/core-ench/evidence/T46.json`, и вернуть дефект в `owner_task`.

## 4. Пошаговая инструкция реализации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T46` и выполнить строго последовательно все 5 этапов квалификации (`S18` §2.1):

### Этап 1. Целостность плана и всех 45 квитанций (`T01..T45`)
1. Выполнить `php tools/bin/plan-check --all | tee storage/hybrid/modernization/T46/plan-check-all.log`.
2. В цикле для всех ID `T01`..`T45` (из `plan/core-ench/execution.json`):
   - запустить `php tools/bin/plan-check --verify-evidence <ID>`;
   - проверить, что `plan/core-ench/evidence/<ID>.json` имеет `"status": "done"` и `0` проверок со статусом `skipped`/`not-run` или `exit_code !== 0`.
   - Сохранить сводный лог в `storage/hybrid/modernization/T46/evidence-T01-T45.log`.
3. Зафиксировать результат в `plan_integrity` (`plan_check_exit`, `tasks_total: 45`, `tasks_done`, `tasks_blocked`).

### Этап 2. Архитектурные, контрактные, документационные и статические gates
Выполнить все 5 системных gates с сохранением полных логов:
```bash
php tools/bin/workspace check | tee storage/hybrid/modernization/T46/workspace-check.log
php tools/bin/contracts check | tee storage/hybrid/modernization/T46/contracts-check.log
php tools/bin/docs-check | tee storage/hybrid/modernization/T46/docs-check.log
php tools/tests/static-arch/run.php | tee storage/hybrid/modernization/T46/static-arch.log
php tools/bin/gate | tee storage/hybrid/modernization/T46/gate.log
```
Зафиксировать каждый `exit_code` и `log_path` в секции `gates` файла `plan/core-ench/evidence/final-qualification.json`.

### Этап 3. Все 15 аварийных и конкурентных сценариев (`F01..F15`)
Выполнить **каждый** из 15 сценариев, сохраняя индивидуальный лог в `storage/hybrid/modernization/T46/F01.log` .. `F15.log` и фиксируя `owner_tasks`, `status`, `binding_mode` (`live` | `double` | `mixed` | `unavailable`), `synthetic_edges`, `exit_code`, `skipped_count`, `duration_ms`, `log_path`:

> **ВАЖНОЕ УТОЧНЕНИЕ CLI (`tools/bin/suite:39`):** `tools/bin/suite` принимает строго `unit|application|integration` (имя `feature` вернёт `exit 64`!). Для модульных Feature-тестов используется сьют `integration`.

- **F01** (`T12`, `T31`):
  `tools/bin/suite public Showcase integration --filter=EnrollmentActivationContourTest` + `bash tools/tests/dev-contour.sh` → `F01.log`
- **F02** (`T11`):
  `tools/bin/suite school Journal integration --filter=HomeworkEffectRecoveryTest` (ветка replay после удалённого `ai.runs.decide` с доведением `jrn_marks` через `jrn_homework_effects`) → `F02.log`
- **F03** (`T11`):
  `tools/bin/suite school Journal integration --filter='HomeworkEffectRecoveryTest|HomeworkTeacherDecisionJourneyTest|HomeworkWorkflowTest|AiAssessmentConfirmContourTest'` (подтверждение отсутствия `ArchiveAttachments` в `DB::transaction` и идемпотентный sweep) → `F03.log`
- **F04** (`T03`):
  `php tools/tests/wire-command-contention.php` + `tools/bin/suite commerce Billing integration --filter=WireDurabilityTest` → `F04.log`
- **F05** (`T18`):
  `bash tools/tests/delivery-fence.sh` + `php tools/tests/delivery-retry-policy.php` → `F05.log`
- **F06** (`T04`, `T18`):
  `php tools/tests/intent-worker-recovery.php` + `bash tools/tests/delivery-fence.sh` → `F06.log`
- **F07** (`T20`, `T27`):
  `php tools/tests/school-rls-policy.php` + `tools/bin/suite school SchoolOrg integration --filter=CalendarDayRlsTest` → `F07.log`
- **F08** (`T13`):
  `bash tools/tests/production-storage-init.sh` → `F08.log`
- **F09** (`T21`):
  `bash tools/tests/production-secrets.sh` → `F09.log`
- **F10** (`T05`, `T21`):
  `php tools/bin/test service student --suite component` (или `tools/bin/suite student`) + `bash tools/tests/compose-session-cookie.sh` → `F10.log`
- **F11** (`T06`, `T23`, `T29`):
  `tools/bin/suite files Files integration --filter='CanonicalBytePurgeTest|DownloadStreamingTest|FileRecoveryVerificationTest'` → `F11.log`
- **F12** (`T10`, `T19`):
  `php tools/tests/wire-fingerprint-compatibility.php` + `php packages/wire/vendor/bin/phpunit -c packages/wire/phpunit.xml` → `F12.log`
- **F13** (`T37`, `T38`):
  `bash tools/tests/image-attestations.sh` + `bash tools/tests/release-admit.sh` + `php tools/tests/binding-evidence.php` → `F13.log`
- **F14** (`T02`, `T09`):
  `php tools/tests/db-function-security.php` + `php tools/tests/db-role-timeouts.php` + `bash tools/tests/db-clean-install.sh` → `F14.log`
- **F15** (`T07`, `T14`, `T24`, `T39`):
  `php tools/tests/ast-facts.php` + `php tools/tests/ctx.php` + `bash tools/tests/docs-check.sh` → `F15.log`

После каждого сценария проверить лог PHPUnit/CLI на наличие маркеров `Skipped`, `Incomplete`, `Risky`, `No tests executed` — любое ненулевое количество `skipped` немедленно запрещает выставление `"status": "pass"`!

### Этап 4. Воспроизводимые замеры производительности (`T44`)
Запустить все 8 бенчмарков единым прогоном:
```bash
php tools/bin/core-benchmark run --all \
  --out=storage/hybrid/modernization/T46/benchmark.json \
  | tee storage/hybrid/modernization/T46/benchmark.log
```
Проверить:
- код выхода строго `0`;
- в `storage/hybrid/modernization/T46/benchmark.json`: `summary.total === 8`, `summary.passed === 8`, `summary.failed === 0`, `summary.status === "pass"`;
- ни у одного сценария нет `"status": "fail"` или `"status": "unavailable"`.

### Этап 5. Образный и релизный checkpoint (`image` + `release-acceptance` + `release-admit`)
1. Выполнить сборку, инвентаризацию и проверку BuildKit attestations (SPDX SBOM + SLSA Provenance `mode=max,version=v1`) для всех 14 сервисных образов (`tools/bin/image`), сохраняя лог в `storage/hybrid/modernization/T46/image-checkpoint.log`.
2. Запустить приёмочные контуры `01–08` с записью квитанций (`binding_mode` проверяется fail-closed):
   ```bash
   bash tools/tests/release-acceptance.sh \
     --receipts-dir=storage/hybrid/modernization/T46/release-receipts \
     | tee storage/hybrid/modernization/T46/release-acceptance.log
   ```
3. Выполнить релизный допуск:
   ```bash
   php tools/bin/release-admit \
     | tee storage/hybrid/modernization/T46/release-admit.log
   ```
   *(Указать точные аргументы `--receipts-dir` / manifest / inventory в соответствии с интерфейсом `tools/bin/release-admit` после `T37` и `T38`.)*

### Шаг 6. Сформировать `plan/core-ench/evidence/final-qualification.json`, обновить `plan/core-ench/acceptance-matrix.md` и записать `plan/core-ench/evidence/T46.json`
1. Записать `plan/core-ench/evidence/final-qualification.json` строго по схеме `edufy.final-qualification.v1` из `S18` §2.4:
   - Применить **Zero-Tolerance Rule (`S18` §2.2)**:
     `"verdict": "qualified"` допускается **ТОЛЬКО** если одновременно истинны все 5 условий:
     - `plan_integrity.plan_check_exit === 0` и `tasks_done === 45` и `tasks_blocked === 0`;
     - все 5 записей в `gates` имеют `exit_code === 0`;
     - `fault_scenarios.passed === 15`, `failed === 0`, `skipped === 0`, `not_run === 0`;
     - `benchmarks.passed === 8`, `failed === 0`;
     - `release_checkpoint.images_built_and_inventoried === 14`, `attestations_verified === 14`, `release_acceptance_exit === 0`, `release_admit_exit === 0`.
   - При **любом** отклонении:
     - заполнить `defect_routing[]` по формату `S18` §2.3 (`scenario`, `owner_task`, `owner_spec`, `command`, `exit_code`, `log_path`, `summary`, `action_required`);
     - выставить `"verdict": "failed"` (или `"blocked"` при недоступности инфраструктуры);
     - в `plan/core-ench/evidence/T46.json` выставить `"status": "blocked"`.
2. Обновить `plan/core-ench/acceptance-matrix.md`:
   - Выровнять команды в столбце «Целевой тест / команда» для `F01..F15` под фактически выполненные валидные CLI (`integration` вместо `feature`, `php tools/bin/test service student --suite component` вместо `...`), сохранив все 15 строк `F01..F15` и все 8 бенчмарков.
   - Добавить краткую секцию «3. Итог финальной квалификации (`T46`)» со ссылкой на `plan/core-ench/evidence/final-qualification.json`, `candidate_commit`, дату, вердикт и сводные цифры 8 бенчмарков из `storage/hybrid/modernization/T46/benchmark.json`.
3. Записать `plan/core-ench/evidence/T46.json` по схеме `S00` §2 (`canonical_metadata_deltas: []`) и прогнать:
   ```bash
   php tools/bin/plan-check --verify-diff T46 | tee storage/hybrid/modernization/T46/plan-check-diff.log
   php tools/bin/plan-check --verify-evidence T46 | tee storage/hybrid/modernization/T46/plan-check-evidence.log
   php tools/bin/plan-check --all | tee storage/hybrid/modernization/T46/plan-check-all-final.log
   ```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- `T46` **не изменяет** ни одного существующего теста и ни одной строки кода.
- Все существующие тесты и gates, созданные и обновлённые в `T01..T45`, исполняются «как есть» в рамках 5 этапов квалификации.
- Единственное обновление документации — синхронизация CLI-команд и фиксация итогового протокола в `plan/core-ench/acceptance-matrix.md`.

## 6. Новые проверки и команды верификации

Обязательные итоговые команды контроля (все логи строго в `storage/hybrid/modernization/T46/`):

```bash
php tools/bin/plan-check --all | tee storage/hybrid/modernization/T46/plan-check-all.log
php tools/bin/workspace check | tee storage/hybrid/modernization/T46/workspace-check.log
php tools/bin/contracts check | tee storage/hybrid/modernization/T46/contracts-check.log
php tools/bin/docs-check | tee storage/hybrid/modernization/T46/docs-check.log
php tools/tests/static-arch/run.php | tee storage/hybrid/modernization/T46/static-arch.log
php tools/bin/gate | tee storage/hybrid/modernization/T46/gate.log
php tools/bin/core-benchmark run --all --out=storage/hybrid/modernization/T46/benchmark.json | tee storage/hybrid/modernization/T46/benchmark.log
bash tools/tests/release-acceptance.sh --receipts-dir=storage/hybrid/modernization/T46/release-receipts | tee storage/hybrid/modernization/T46/release-acceptance.log
php tools/bin/release-admit | tee storage/hybrid/modernization/T46/release-admit.log
php tools/bin/plan-check --verify-diff T46 | tee storage/hybrid/modernization/T46/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T46 | tee storage/hybrid/modernization/T46/plan-check-evidence.log
```
Плюс 15 индивидуальных прогонов `F01..F15` в `storage/hybrid/modernization/T46/F01.log` .. `F15.log` и проверка 14 образов/attestations в `storage/hybrid/modernization/T46/image-checkpoint.log`.

Ожидаемый результат для `"verdict": "qualified"`: `exit 0` на всех командах, `15/15` сценариев `F01..F15` без единого `skipped`/`not-run`, `8/8` бенчмарков `pass`, `14/14` образов с верифицированными attestations.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:** `T46` не вносит изменений в исполняемый код, схемы БД, контракты или контейнеры.
- **Безопасный откат / перезапуск после фикса дефекта:** если квалификация завершилась с `"verdict": "failed"` и `defect_routing[]`, правки выполняются строго в переоткрытой `owner_task` и её барьере (с последующим `T45`), после чего `T46` перезапускается заново и перезаписывает `plan/core-ench/evidence/final-qualification.json`, `plan/core-ench/evidence/T46.json` и сводку в `plan/core-ench/acceptance-matrix.md`.

## 8. Ловушки ревьюера

Чеклист для `reviewer_traps_verified` в `plan/core-ench/evidence/T46.json`:
1. **Нулевая терпимость к `skipped` / `not-run`:** в `plan/core-ench/evidence/final-qualification.json` `fault_scenarios.total === 15`, `skipped === 0`, `not_run === 0`; ни один пропущенный или недоступный тест не помечен как `pass`.
2. **Все 45 предшествующих квитанций проверены:** `T01..T45` прошли `plan-check --verify-evidence` и имеют `"status": "done"`.
3. **Запрет ad-hoc фиксов соблюдён:** `plan-check --verify-diff T46` вернул `exit 0`; изменены только `plan/core-ench/acceptance-matrix.md`, `plan/core-ench/evidence/final-qualification.json`, `plan/core-ench/evidence/T46.json`; при провале любого шага дефект маршрутизирован в `defect_routing[]`, а статус `T46` — `"blocked"`.
4. **Все 8 бенчмарков выполнены на `candidate_commit`:** `storage/hybrid/modernization/T46/benchmark.json` имеет `schema_version: "edufy.core-benchmark.v1"`, `summary.passed === 8`, `summary.failed === 0`.
5. **Образный и релизный checkpoint не пропущен:** собраны и проинвентаризированы 14 образов, проверены BuildKit SBOM + SLSA attestations, пройдены `release-acceptance.sh` (с `binding_mode`) и `release-admit`.
6. **Корректный вызов `tools/bin/suite`:** все модульные сценарии запущены через `integration` (а не `feature`, который даёт `exit 64`), и обновлённые команды зафиксированы в `plan/core-ench/acceptance-matrix.md`.
7. **Все логи лежат строго в `storage/hybrid/modernization/T46/`:** ни одного лога внутри `packages/`, `modules/` или `apps/`.
