---
id: T16
slug: school-module-dependency-inversion
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S13]
audits: [BOUND]
evidence: plan/core-ench/evidence/T16.json
log_dir: storage/hybrid/modernization/T16
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T16: Разорвать цикл `SchoolOrg <-> Contingent`: перенести 4 контракта в `SchoolOrg\Contracts` и адаптеры в `Contingent`

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` в сервисе `school` существует производственный цикл зависимостей между базовым модулем организационной структуры `SchoolOrg` и модулем контингента `Contingent`:

1. `modules/school/SchoolOrg/composer.json:8` требует `"edufy/contingent": "dev-main"` в секции `require`, в то время как `modules/school/Contingent/composer.json:10` требует `"edufy/school-org": "dev-main"` в секции `require`.
2. Причина цикла — ровно **4 production-файла** внутри `modules/school/SchoolOrg/src/`, напрямую импортирующих `Contingent\Contracts`:
   - `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportDrafts.php:7,104` (`Contingent\Contracts\ClassRosterIntervals`)
   - `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportRosterDrafts.php:7,15` (`Contingent\Contracts\ClassRosterIntervalsReader`)
   - `modules/school/SchoolOrg/src/Presentation/Internal/StructureHandlers.php:7,28,72` (`Contingent\Contracts\SchoolAudienceReader`)
   - `modules/school/SchoolOrg/src/Infrastructure/Authorization/LocalSchoolMembershipReader.php:7,14-36` (`Contingent\Contracts\SchoolMembershipReader`)
3. Из-за этого цикла невозможно выстроить строгий горизонтальный DAG модулей сервиса `school` (обязательное предусловие для `T30` горизонтального Deptrac).

**Цель задачи:** применить Dependency Inversion — определить 5 потребительских контрактов/DTO в `modules/school/SchoolOrg/src/Contracts/`, перевести 4 файла `SchoolOrg/src/` на них, реализовать 3 делегирующих адаптера в `modules/school/Contingent/src/Infrastructure/SchoolOrg/` (сохранив 100% существующих `Contingent\Contracts` для `Journal`, `Clubs`, `Timetable`), удалить `"edufy/contingent"` из `require` в `SchoolOrg/composer.json` (оставив только в `require-dev` для фикстурных тестов), и закрепить ацикличность тестом `tools/tests/school-module-dag.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D10` (разрыв цикла `SchoolOrg <-> Contingent`).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S13-module-boundaries-and-static-gates.md`: Часть I (§1.1–§1.3) и чеклист ревьюера (`T16`).
- Из `read_scope` и `modify`:
  - `modules/school/Contingent/composer.json` (`L1-30`)
  - `modules/school/SchoolOrg/composer.json` (`L1-30`)
  - `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportDrafts.php`
  - `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportRosterDrafts.php`
  - `modules/school/SchoolOrg/src/Presentation/Internal/StructureHandlers.php`
  - `modules/school/SchoolOrg/src/Infrastructure/Authorization/LocalSchoolMembershipReader.php`
  - `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php` (`L85-305`)
  - `modules/school/Contingent/src/ContingentServiceProvider.php` (`L113-169`)
  - `modules/school/SchoolOrg/tests/Unit/SchoolCoreLocalPortsTest.php`
  - `modules/school/SchoolOrg/tests/Feature/Reports/AttendanceReportRosterConsumerTest.php`
  - Также прочитать (только чтение!) `modules/school/SchoolOrg/tests/Unit/Reports/AttendanceReportRosterTest.php`, чтобы проверить совместимость unit-тестов (`S13` §1.3 п.4)!

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T16`):

### Разрешено изменять (`modify`)
- `modules/school/SchoolOrg/composer.json`
- `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportDrafts.php`
- `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportRosterDrafts.php`
- `modules/school/SchoolOrg/src/Presentation/Internal/StructureHandlers.php`
- `modules/school/SchoolOrg/src/Infrastructure/Authorization/LocalSchoolMembershipReader.php`
- `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`
- `modules/school/Contingent/src/ContingentServiceProvider.php`
- `modules/school/SchoolOrg/tests/Unit/SchoolCoreLocalPortsTest.php`
- `modules/school/SchoolOrg/tests/Unit/Reports/AttendanceReportRosterTest.php`
- `modules/school/SchoolOrg/tests/Feature/Reports/AttendanceReportRosterConsumerTest.php`

### Разрешено создавать (`create`)
- `modules/school/SchoolOrg/src/Contracts/ClassRosterIntervals.php`
- `modules/school/SchoolOrg/src/Contracts/ClassRosterIntervalsReader.php`
- `modules/school/SchoolOrg/src/Contracts/SchoolAudienceReader.php`
- `modules/school/SchoolOrg/src/Contracts/SchoolMembershipReader.php`
- `modules/school/SchoolOrg/src/Contracts/SchoolMembershipData.php`
- `modules/school/Contingent/src/Infrastructure/SchoolOrg/ClassRosterAdapter.php`
- `modules/school/Contingent/src/Infrastructure/SchoolOrg/SchoolAudienceAdapter.php`
- `modules/school/Contingent/src/Infrastructure/SchoolOrg/SchoolMembershipAdapter.php`
- `tools/tests/school-module-dag.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T16.json`

### Область чтения (`read_scope`)
- `modules/school/Contingent/composer.json`

### Не трогать / Out-of-Scope
- `apps/school/composer.lock` — **ЗАПРЕЩЕНО** изменять в `T16`! Обновление `apps/school/composer.lock` после правки `SchoolOrg/composer.json` выполняется в интеграционном барьере `T17` (передаётся через `canonical_metadata_deltas`).
- Существующие контракты `modules/school/Contingent/src/Contracts/` — не удалять и не переименовывать, чтобы не ломать `Journal`, `Clubs`, `Timetable` и тесты `Contingent`.
- Любые файлы из `plan/core-ench/inventory/generated-files.json` (включая `architecture/generated/dependencies.json`, `architecture/manifests/modules.json`, `apps/school/bootstrap/catalog/modules.json` — регенерируются в `T17`).
- Горизонтальный Deptrac (`tools/deptrac/modules-school.yaml`) — это задача `T30`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать 5 новых контрактов/DTO в `modules/school/SchoolOrg/src/Contracts/`
Точно по `S13` §1.2 (ни один из 5 файлов не имеет права импортировать `Contingent`!):
1. `modules/school/SchoolOrg/src/Contracts/ClassRosterIntervals.php`: `final readonly class` с `VERSION = 'contingent.class-term-intervals.v1'`, полями `ClassTermContext $context`, `array $intervals`, `string $revision`, `string $observedAt`, `string $fetchedAt` и методом `reportSource(): array`.
2. `modules/school/SchoolOrg/src/Contracts/ClassRosterIntervalsReader.php`: интерфейс с `read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassRosterIntervals`.
3. `modules/school/SchoolOrg/src/Contracts/SchoolAudienceReader.php`: интерфейс с 6 методами (`isStudentEnrolled`, `classStudentIds`, `classTeacherUserIds`, `schoolStudentIds`, `schoolStaffUserIds`, `classArchiveFacts`).
4. `modules/school/SchoolOrg/src/Contracts/SchoolMembershipData.php`: `final readonly class` с полями `bool $student`, `bool $parent`, `array $positions`, `array $homeroomClassIds`, `?CarbonImmutable $latestUpdate = null` и методом `hasMembership(): bool`.
5. `modules/school/SchoolOrg/src/Contracts/SchoolMembershipReader.php`: интерфейс с 4 методами (`schoolIds`, `inSchool`, `activeStaffUserIds`, `adminDirectorStaffUserIds`).

### Шаг 2. Перевести 4 файла `SchoolOrg/src/` на `SchoolOrg\Contracts`
1. `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportDrafts.php`: заменить `use Contingent\Contracts\ClassRosterIntervals;` (`L7`) на `use SchoolOrg\Contracts\ClassRosterIntervals;`.
2. `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportRosterDrafts.php`: заменить `use Contingent\Contracts\ClassRosterIntervalsReader;` (`L7`) на `use SchoolOrg\Contracts\ClassRosterIntervalsReader;`.
3. `modules/school/SchoolOrg/src/Presentation/Internal/StructureHandlers.php`: заменить `use Contingent\Contracts\SchoolAudienceReader;` (`L7`) на `use SchoolOrg\Contracts\SchoolAudienceReader;`.
4. `modules/school/SchoolOrg/src/Infrastructure/Authorization/LocalSchoolMembershipReader.php`: заменить `use Contingent\Contracts\SchoolMembershipReader` (`L7`) на `use SchoolOrg\Contracts\SchoolMembershipReader as SchoolOrgMemberships;`, в `inSchool()` маппить `SchoolOrg\Contracts\SchoolMembershipData` в `SchoolOrg\Application\Ports\School\SchoolMembershipData` (сохраняя внутренний порт `SchoolOrg\Application\Ports\School\SchoolMembershipReader`).

### Шаг 3. Создать 3 адаптера в `modules/school/Contingent/src/Infrastructure/SchoolOrg/`
Все 3 адаптера реализуют интерфейсы `SchoolOrg\Contracts` и делегируют в существующие `Contingent\Contracts` (не удаляя и не ломая `Contingent\Contracts`!):
1. `modules/school/Contingent/src/Infrastructure/SchoolOrg/ClassRosterAdapter.php` (`implements \SchoolOrg\Contracts\ClassRosterIntervalsReader`): инжектит `\Contingent\Contracts\ClassRosterIntervalsReader`, в `read(...)` конвертирует результат в `new \SchoolOrg\Contracts\ClassRosterIntervals($r->context, $r->intervals, $r->revision, $r->observedAt, $r->fetchedAt)`.
2. `modules/school/Contingent/src/Infrastructure/SchoolOrg/SchoolAudienceAdapter.php` (`implements \SchoolOrg\Contracts\SchoolAudienceReader`): инжектит `\Contingent\Contracts\SchoolAudienceReader` и делегирует все 6 методов 1-в-1.
3. `modules/school/Contingent/src/Infrastructure/SchoolOrg/SchoolMembershipAdapter.php` (`implements \SchoolOrg\Contracts\SchoolMembershipReader`): инжектит `\Contingent\Contracts\SchoolMembershipReader`, делегирует `schoolIds`, `activeStaffUserIds`, `adminDirectorStaffUserIds`, а в `inSchool()` маппит `\Contingent\Contracts\SchoolMembershipData` в `new \SchoolOrg\Contracts\SchoolMembershipData($d->student, $d->parent, $d->positions, $d->homeroomClassIds, $d->latestUpdate)`.

### Шаг 4. Обновить `ContingentServiceProvider.php`, `SchoolOrgServiceProvider.php` и `SchoolOrg/composer.json`
1. В `modules/school/Contingent/src/ContingentServiceProvider.php` (`register()`, `L141-163`): зарегистрировать через `$this->app->bind(...)`:
   - `\SchoolOrg\Contracts\ClassRosterIntervalsReader::class` → `Infrastructure\SchoolOrg\ClassRosterAdapter::class`
   - `\SchoolOrg\Contracts\SchoolAudienceReader::class` → `Infrastructure\SchoolOrg\SchoolAudienceAdapter::class`
   - `\SchoolOrg\Contracts\SchoolMembershipReader::class` → `Infrastructure\SchoolOrg\SchoolMembershipAdapter::class`
2. В `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`:
   - Убедиться, что нет ни одного `use Contingent\...`!
   - Если `SchoolOrgServiceProvider` регистрирует дефолтные/fail-closed заглушки для этих 3 интерфейсов, использовать строго **`bindIf`** (НИКОГДА `bind`!), чтобы не перезаписать реальные адаптеры `ContingentServiceProvider` независимо от порядка загрузки провайдеров.
3. В `modules/school/SchoolOrg/composer.json`:
   - **Удалить** `"edufy/contingent": "dev-main"` из секции **`require`** (`L8`).
   - **Сохранить** `"edufy/contingent": "dev-main"` в секции **`require-dev`** (`L20`), чтобы фикстурные тесты в `SchoolOrg/tests/` продолжали работать.

### Шаг 5. Обновить тесты `SchoolOrg` и создать `tools/tests/school-module-dag.php`
1. Обновить `modules/school/SchoolOrg/tests/Unit/SchoolCoreLocalPortsTest.php`, `modules/school/SchoolOrg/tests/Unit/Reports/AttendanceReportRosterTest.php` (заменить оба импорта `Contingent\Contracts\ClassRosterIntervals*` на `SchoolOrg\Contracts\ClassRosterIntervals*`, чтобы исключить `TypeError` на строках 43 и 64!) и `modules/school/SchoolOrg/tests/Feature/Reports/AttendanceReportRosterConsumerTest.php`, переведя их привязки/моки на новые контракты `SchoolOrg\Contracts` и проверив работу адаптеров `Contingent`.
2. Создать `tools/tests/school-module-dag.php`:
   - Читает `composer.json` всех 5 модулей сервиса `school` (`SchoolOrg`, `Contingent`, `Journal`, `Timetable`, `Clubs`).
   - Строит ориентированный граф зависимостей по секции `require` (только внутренние пакеты `edufy/...` сервиса `school`).
   - Запускает алгоритм Кана (топологическая сортировка) и проверяет:
     1) **0 циклов** (число отсортированных вершин равно числу модулей);
     2) `modules/school/SchoolOrg/composer.json` `require` НЕ содержит `edufy/contingent`;
     3) Рекурсивный скан всех `.php` файлов в `modules/school/SchoolOrg/src/` подтверждает **0** вхождений `Contingent\\` (в `use`, typehints, docblocks или строковых FQCN).

### Шаг 6. Зафиксировать `canonical_metadata_deltas` для `T17`
В `plan/core-ench/evidence/T16.json` добавить `canonical_metadata_deltas`:
- `target_barrier: "T17"`, `kind: "composer_and_dependency_graph"`, `reason: "Removed edufy/contingent from SchoolOrg/composer.json require and added SchoolOrg\\Contracts + Contingent adapters"`, `commands: ["composer -d apps/school update --lock --no-interaction", "php tools/bin/workspace manifest --write", "php tools/bin/workspace check"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без регрессий:**
  - Все интеграционные тесты `Contingent` (`tools/bin/suite school Contingent integration`) и остальные потребители `Contingent\Contracts` (`Journal`, `Timetable`, `Clubs`).
  - Правило `W9` в `tools/bin/workspace check` (в `SchoolOrg/database/migrations/` нет FK на таблицы `Contingent`).
- **Намеренно обновляется:**
  - `modules/school/SchoolOrg/tests/Unit/SchoolCoreLocalPortsTest.php`, `modules/school/SchoolOrg/tests/Unit/Reports/AttendanceReportRosterTest.php` и `modules/school/SchoolOrg/tests/Feature/Reports/AttendanceReportRosterConsumerTest.php` переводятся на контракты `SchoolOrg\Contracts`. Прогон `tools/bin/suite school SchoolOrg unit` обязателен и должен завершиться с `exit 0`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T16

php tools/tests/school-module-dag.php \
  2>&1 | tee storage/hybrid/modernization/T16/school-module-dag.log

tools/bin/suite school SchoolOrg integration \
  2>&1 | tee storage/hybrid/modernization/T16/school-org-integration.log

tools/bin/suite school Contingent integration \
  2>&1 | tee storage/hybrid/modernization/T16/contingent-integration.log

tools/bin/suite school SchoolOrg unit \
  2>&1 | tee storage/hybrid/modernization/T16/school-org-unit.log

php tools/bin/plan-check --verify-diff T16 \
  2>&1 | tee storage/hybrid/modernization/T16/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T16 \
  2>&1 | tee storage/hybrid/modernization/T16/plan-check-evidence.log
```

**Ожидаемые результаты:**
- `school-module-dag.log`: `exit 0` (ациклический DAG, 0 вхождений `Contingent\\` в `SchoolOrg/src/`).
- `school-org-integration.log` и `contingent-integration.log`: `exit 0`, 0 skipped.
- `school-org-unit.log`: зафиксировать полный вывод (проверить `SchoolCoreLocalPortsTest` и `AttendanceReportRosterTest`).
- `plan-check --verify-diff T16` и `--verify-evidence T16`: `exit 0` (`apps/school/composer.lock` НЕ изменён в `T16`!).

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Существующие интерфейсы `Contingent\Contracts` полностью сохранены, поэтому модули `Journal`, `Timetable`, `Clubs` и все тесты `Contingent` не ломаются.
  - В контейнере `apps/school` оба провайдера (`SchoolOrgServiceProvider` и `ContingentServiceProvider`) активны одновременно, и `ContingentServiceProvider` через `bind()` привязывает реальные адаптеры к `SchoolOrg\Contracts`.
- **Безопасный откат:**
  - Миграции БД не затрагиваются; возврат `SchoolOrg/composer.json`, 4 файлов `SchoolOrg/src/`, двух провайдеров и удаление 8 новых классов полностью откатывают задачу.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T16.json`:

- [ ] `"edufy/contingent"` полностью удалён из `require` в `modules/school/SchoolOrg/composer.json` и оставлен только в `require-dev`.
- [ ] `grep -rn 'Contingent\\' modules/school/SchoolOrg/src/` возвращает ровно `0` строк (включая `SchoolOrgServiceProvider.php` и все 5 новых файлов `SchoolOrg/src/Contracts/`).
- [ ] `ContingentServiceProvider` биндит все 3 адаптера (`ClassRosterAdapter`, `SchoolAudienceAdapter`, `SchoolMembershipAdapter`) через `bind()`, а `SchoolOrgServiceProvider` не перезаписывает их (`bindIf` или отсутствие перекрывающего `bind`).
- [ ] Существующие `Contingent\Contracts` не удалены и не сломаны для `Journal`/`Clubs`/`Timetable`/`Contingent`.
- [ ] `tools/tests/school-module-dag.php` выполняет топологическую сортировку (алгоритм Кана) и доказывает ацикличность `require`-графа всех 5 модулей `school`.
- [ ] `apps/school/composer.lock` и файлы из `plan/core-ench/inventory/generated-files.json` не изменены в `T16` (переданы в `canonical_metadata_deltas` для `T17`); `plan-check --verify-diff T16` возвращает `exit 0`.
- [ ] Прогнаны `SchoolOrg integration`, `Contingent integration` и `SchoolOrg unit` (с проверкой `AttendanceReportRosterTest.php`).
