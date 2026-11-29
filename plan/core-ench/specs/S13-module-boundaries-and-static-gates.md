# S13: Границы модулей, Инверсия цикла `SchoolOrg <-> Contingent`, Горизонтальный Deptrac, Larastan и `oasdiff` Gate

> **Применяется к задачам:** `T16` (разрыв цикла `SchoolOrg <-> Contingent`), `T30` (горизонтальный Deptrac per-module + `modules-baseline.yaml`, `NoImplicitQueryBuilderCall`, усиление ShipMonk), `T40` (блокирующий `oasdiff` N/N-1 gate в `tools/bin/gate` и `.github/workflows/tests.yml`)
> **Реальные исходники (`6503d7ba6`):**
> - `modules/school/SchoolOrg/composer.json:6-23` (`"edufy/contingent": "dev-main"` в `require` `L8` и `require-dev` `L20`)
> - `modules/school/Contingent/composer.json:10` (`"edufy/school-org": "dev-main"` — образует цикл!)
> - 4 production-файла `SchoolOrg/src/`, импортирующие `Contingent\Contracts\*`:
>   1. `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportDrafts.php:7,104` (`Contingent\Contracts\ClassRosterIntervals`)
>   2. `modules/school/SchoolOrg/src/Application/Reports/AttendanceReportRosterDrafts.php:7,15` (`Contingent\Contracts\ClassRosterIntervalsReader`)
>   3. `modules/school/SchoolOrg/src/Presentation/Internal/StructureHandlers.php:7,28,72` (`Contingent\Contracts\SchoolAudienceReader`)
>   4. `modules/school/SchoolOrg/src/Infrastructure/Authorization/LocalSchoolMembershipReader.php:7,14-36` (`Contingent\Contracts\SchoolMembershipReader`)
> - `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php:85-305`
> - `modules/school/Contingent/src/ContingentServiceProvider.php:113-169`
> - `tools/deptrac/layers.yaml:1-26` и `tools/deptrac/baseline.yaml:1-40`
> - `tools/bin/isolation:100-248` (генерируемый `phpstan.neon` `L112-116`, ShipMonk `composer-dependency-analyser` `L188-247`)
> - `tools/vendor/larastan/larastan/extension.neon:84-85,450` (`noImplicitQueryBuilderCall` → `Larastan\Larastan\Rules\NoImplicitQueryBuilderCallRule`)
> - `tools/bin/workspace:378-416` (правило `W9` — проверяет `require`, НЕ `require-dev`)
> - `tools/bin/gate:260-278` (шаги `contracts` и `deptrac`/`static-arch`)
> - `.github/workflows/tests.yml:443-469` (job `contracts`) и `tools/tests/ci-gate.php:14`

---

## Часть I. Разрыв цикла `SchoolOrg <-> Contingent` (`T16`)

### 1.1. Суть инверсии зависимостей (Dependency Inversion)

Сейчас в сервисе `school` есть производственный цикл в `composer.json`:
`edufy/school-org` (`require`) → `edufy/contingent` (`require`) → `edufy/school-org`.

При этом `SchoolOrg` является базовым модулем организационной структуры (`org_schools`, `org_classes`, `org_academic_years`, `org_calendar_days`), от которого законно зависят `Contingent`, `Timetable`, `Journal`, `Clubs`. В `SchoolOrg/src/` есть ровно **4 файла**, импортирующих 4 контракта `Contingent\Contracts\*`.

Целевое направление зависимостей (строгий DAG в `require`):
```text
SchoolOrg  <───  Contingent  (реализует SchoolOrg\Contracts\* через адаптеры)
    ^  ^  ^
    |  |  └── Clubs
    |  └───── Journal
    └──────── Timetable
```

### 1.2. Пять новых контрактов в `modules/school/SchoolOrg/src/Contracts/`

Ни один из этих файлов НЕ имеет права импортировать `Contingent\*`!

1. **`modules/school/SchoolOrg/src/Contracts/ClassRosterIntervals.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace SchoolOrg\Contracts;

   /** Sensitive transient source data. Not serializable report content, admission or a closure receipt. */
   final readonly class ClassRosterIntervals
   {
       public const string VERSION = 'contingent.class-term-intervals.v1';

       /** @param list<array<string, mixed>> $intervals Provenance-preserving, half-open class participation. */
       public function __construct(
           public ClassTermContext $context,
           public array $intervals,
           public string $revision,
           public string $observedAt,
           public string $fetchedAt,
       ) {}

       /** @return array<string, mixed> Value-only envelope without student IDs, row IDs, individual intervals or counts. */
       public function reportSource(): array
       {
           return [
               'owner' => 'Contingent',
               'existing_port' => 'ClassRosterIntervalsReader.read',
               'missing_input' => 'historical_roster_baseline_and_frontier_missing',
               'returned_scope' => $this->context->selection->ids(),
               'validity' => 'current',
               'availability' => 'available',
               'source_revision' => $this->revision,
               'checkpoint' => null,
               'observed_at' => $this->observedAt,
               'fetched_at' => $this->fetchedAt,
               'completeness' => 'partial',
               'coverage' => [
                   'from' => $this->context->facts['term']['starts_on'],
                   'to' => $this->context->facts['term']['ends_on'],
                   'gaps' => ['verified_opening_baseline_missing', 'authoritative_change_frontier_missing'],
               ],
               'unit' => 'student_interval',
           ];
       }
   }
   ```

2. **`modules/school/SchoolOrg/src/Contracts/ClassRosterIntervalsReader.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace SchoolOrg\Contracts;

   interface ClassRosterIntervalsReader
   {
       /** Current retained enrollment facts for historical dates, not proof of complete history. */
       public function read(
           ClassTermContext $context,
           string $actorId,
           ?string $expectedRevision = null,
           int $rowLimit = 10000,
       ): ClassRosterIntervals;
   }
   ```

3. **`modules/school/SchoolOrg/src/Contracts/SchoolAudienceReader.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace SchoolOrg\Contracts;

   /** Consumer-owned read port for class archive & audience facts supplied by Contingent. */
   interface SchoolAudienceReader
   {
       public function isStudentEnrolled(string $studentId, string $schoolId): bool;

       /** @return list<string> */
       public function classStudentIds(string $classId, bool $includeHistorical): array;

       /** @return list<string> */
       public function classTeacherUserIds(string $classId): array;

       /** @return list<string> */
       public function schoolStudentIds(string $schoolId): array;

       /** @return list<string> */
       public function schoolStaffUserIds(string $schoolId): array;

       /** @return array{school_id: string, class_id: string, year_is_current: bool}|null */
       public function classArchiveFacts(string $classId): ?array;
   }
   ```

4. **`modules/school/SchoolOrg/src/Contracts/SchoolMembershipData.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace SchoolOrg\Contracts;

   use Carbon\CarbonImmutable;

   final readonly class SchoolMembershipData
   {
       /**
        * @param  list<string>  $positions
        * @param  list<string>  $homeroomClassIds
        */
       public function __construct(
           public bool $student,
           public bool $parent,
           public array $positions,
           public array $homeroomClassIds,
           public ?CarbonImmutable $latestUpdate = null,
       ) {}

       public function hasMembership(): bool
       {
           return $this->student || $this->parent || $this->positions !== [];
       }
   }
   ```

5. **`modules/school/SchoolOrg/src/Contracts/SchoolMembershipReader.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace SchoolOrg\Contracts;

   interface SchoolMembershipReader
   {
       /** @return list<string> */
       public function schoolIds(string $userId): array;

       public function inSchool(string $userId, string $schoolId): SchoolMembershipData;

       /** @return list<string> */
       public function activeStaffUserIds(): array;

       /** @return list<string> */
       public function adminDirectorStaffUserIds(): array;
   }
   ```

### 1.3. Обновление 4 файлов в `SchoolOrg/src/` и 3 адаптеров в `Contingent/src/Infrastructure/SchoolOrg/`

1. **В `SchoolOrg/src/`** заменить `use Contingent\Contracts\*` на `use SchoolOrg\Contracts\*`:
   - `AttendanceReportDrafts.php:7` → `use SchoolOrg\Contracts\ClassRosterIntervals;`
   - `AttendanceReportRosterDrafts.php:7` → `use SchoolOrg\Contracts\ClassRosterIntervalsReader;`
   - `StructureHandlers.php:7` → `use SchoolOrg\Contracts\SchoolAudienceReader;`
   - `LocalSchoolMembershipReader.php:7` → `use SchoolOrg\Contracts\SchoolMembershipReader as SchoolOrgMemberships;` (а метод `inSchool()` маппит `SchoolOrg\Contracts\SchoolMembershipData` → `SchoolOrg\Application\Ports\School\SchoolMembershipData`, сохраняя совместимость с внутренним портом `SchoolOrg\Application\Ports\School\SchoolMembershipReader`).

2. **В `modules/school/Contingent/src/Infrastructure/SchoolOrg/`** создать 3 адаптера (сохраняя 100% существующих `Contingent\Contracts\*` для остальных потребителей — `Journal`, `Clubs`, `Timetable`, `Contingent` тестов!):
   - `ClassRosterAdapter implements \SchoolOrg\Contracts\ClassRosterIntervalsReader`: инжектит `\Contingent\Contracts\ClassRosterIntervalsReader`, в `read(...)` вызывает `$r = $this->inner->read(...)` и возвращает `new \SchoolOrg\Contracts\ClassRosterIntervals($r->context, $r->intervals, $r->revision, $r->observedAt, $r->fetchedAt)`.
   - `SchoolAudienceAdapter implements \SchoolOrg\Contracts\SchoolAudienceReader`: инжектит `\Contingent\Contracts\SchoolAudienceReader` и делегирует все 6 методов.
   - `SchoolMembershipAdapter implements \SchoolOrg\Contracts\SchoolMembershipReader`: инжектит `\Contingent\Contracts\SchoolMembershipReader`, делегирует `schoolIds`, `activeStaffUserIds`, `adminDirectorStaffUserIds`, а в `inSchool()` маппит `\Contingent\Contracts\SchoolMembershipData` → `new \SchoolOrg\Contracts\SchoolMembershipData($d->student, $d->parent, $d->positions, $d->homeroomClassIds, $d->latestUpdate)`.

3. **Привязки в ServiceProviders:**
   - В `ContingentServiceProvider::register()` (`L141-163`):
     ```php
     $this->app->bind(\SchoolOrg\Contracts\ClassRosterIntervalsReader::class, Infrastructure\SchoolOrg\ClassRosterAdapter::class);
     $this->app->bind(\SchoolOrg\Contracts\SchoolAudienceReader::class, Infrastructure\SchoolOrg\SchoolAudienceAdapter::class);
     $this->app->bind(\SchoolOrg\Contracts\SchoolMembershipReader::class, Infrastructure\SchoolOrg\SchoolMembershipAdapter::class);
     ```
   - В `SchoolOrgServiceProvider::register()`: использовать `bindIf` (НЕ `bind`, чтобы не перезаписать реальные адаптеры `ContingentServiceProvider` независимо от порядка загрузки провайдеров!) к fail-closed анонимным/unavailable-заглушкам или не перекрывать привязки `Contingent` (если `SchoolOrg` загружается раньше `Contingent`, `ContingentServiceProvider::bind(...)` всегда побеждает; если позже — `bindIf` сохраняет привязку `Contingent`!).

4. **`SchoolOrg/composer.json` и замыкание `require-dev` / `W9`:**
   - **Удалить** `"edufy/contingent": "dev-main"` из секции **`require`** (`L8`).
   - **Сохранить** `"edufy/contingent": "dev-main"` в **`require-dev`** (`L20`), потому что `SchoolOrg/tests/` (10+ фикстурных тестов, например `EnrollmentOrderFixture.php`, `AttendanceReportCountsTest.php`) используют модели и фабрики `Contingent` для интеграционных фикстур.
   - **Проверка правила `W9` (`tools/bin/workspace:378-416`):** `W9` проверяет только `require` для SQL-ссылок `Schema::table`/`->on`/`constrained`/`REFERENCES`. В `SchoolOrg/database/migrations/` уже нет прямых FK на таблицы `Contingent` (в `2026_09_13_020139_add_homeroom_staff_id_to_org_classes_table.php:10` FK намеренно перенесён в `Contingent`), поэтому `php tools/bin/workspace check` проходит без нарушений `W9`!
   - **Обязательный тест `tools/tests/school-module-dag.php`:** строит ориентированный граф `require` всех модулей сервиса `school` (`SchoolOrg`, `Contingent`, `Journal`, `Timetable`, `Clubs`), выполняет топологическую сортировку (алгоритм Кана) и проверяет: (1) граф `require` строго ацикличен (0 циклов), (2) `SchoolOrg/composer.json` `require` НЕ содержит `edufy/contingent`, (3) ни один файл в `modules/school/SchoolOrg/src/` не содержит строку `Contingent\`.
   - **Важное предупреждение по `SchoolOrg/tests/Unit/Reports/AttendanceReportRosterTest.php`:** этот unit-тест (`L7-8,36,40,62`) создаёт `Contingent\Contracts\ClassRosterIntervals` и мокает `Contingent\Contracts\ClassRosterIntervalsReader` напрямую. Обязательно прогнать `tools/bin/suite school SchoolOrg unit` после `T16`: если `AttendanceReportRosterTest.php` падает с `TypeError`, зафиксировать в `plan/core-ench/evidence/T16.json` и обновить 2 строки `use` (или сделать `SchoolOrg\Application\Reports` совместимым через `SchoolOrg\Contracts\ClassRosterIntervals` и согласовать `AttendanceReportRosterTest.php` в барьере).

---

## Часть II. Горизонтальный Deptrac, Larastan `NoImplicitQueryBuilderCall` и Усиление ShipMonk (`T30`)

### 2.1. Горизонтальный per-module Deptrac для 4 многомодульных сервисов

В Edufy 4 сервиса содержат > 1 модуля:
- `school`: `SchoolOrg`, `Contingent`, `Journal`, `Timetable`, `Clubs`
- `commerce`: `Billing`, `Marketplace`
- `content`: `Library`, `ContentStudio`, `Tutoring`
- `community`: `Social`, `Messenger`

Текущий `tools/deptrac/layers.yaml` проверяет только **вертикальные** слои (`Domain -> Application -> Infrastructure -> Presentation`) внутри модулей и **не видит** горизонтальных утечек `ModuleA -> ModuleB\Domain\Models\*` (или `ModuleB\Infrastructure\*`)!

#### Правило горизонтальных границ
Любой модуль `M` внутри сервиса имеет два слоя:
- `M_Contracts` (`^M\\Contracts\\.*`) — публичный фасад модуля;
- `M_Internal` (`^M\\(?!Contracts\\).*`) — всё остальное (`Domain`, `Application`, `Infrastructure`, `Presentation`, `ServiceProvider`).

**Инвариант:** `ModuleA_Internal` может зависеть от своего `ModuleA_Contracts` и от `ModuleB_Contracts` разрешённых соседей, но **НИКОГДА** от `ModuleB_Internal` (включая `ModuleB\Domain\Models\*`!).

#### Пример `tools/deptrac/modules-school.yaml` (аналогично для `commerce`, `content`, `community`)

```yaml
imports:
  - modules-baseline.yaml

deptrac:
  paths:
    - ../../modules/school
  exclude_files:
    - '#/tests/#'
    - '#/database/#'
    - '#/vendor/#'
  layers:
    - name: SchoolOrg_Contracts
      collectors: [{ type: classLike, value: '^SchoolOrg\\Contracts\\.*' }]
    - name: SchoolOrg_Internal
      collectors: [{ type: classLike, value: '^SchoolOrg\\(?!Contracts\\).*' }]

    - name: Contingent_Contracts
      collectors: [{ type: classLike, value: '^Contingent\\Contracts\\.*' }]
    - name: Contingent_Internal
      collectors: [{ type: classLike, value: '^Contingent\\(?!Contracts\\).*' }]

    - name: Timetable_Contracts
      collectors: [{ type: classLike, value: '^Timetable\\Contracts\\.*' }]
    - name: Timetable_Internal
      collectors: [{ type: classLike, value: '^Timetable\\(?!Contracts\\).*' }]

    - name: Journal_Contracts
      collectors: [{ type: classLike, value: '^Journal\\Contracts\\.*' }]
    - name: Journal_Internal
      collectors: [{ type: classLike, value: '^Journal\\(?!Contracts\\).*' }]

    - name: Clubs_Contracts
      collectors: [{ type: classLike, value: '^Clubs\\Contracts\\.*' }]
    - name: Clubs_Internal
      collectors: [{ type: classLike, value: '^Clubs\\(?!Contracts\\).*' }]

  ruleset:
    # SchoolOrg — корень DAG (после T16 не зависит ни от одного соседа!)
    SchoolOrg_Contracts: []
    SchoolOrg_Internal:  [SchoolOrg_Contracts]

    Contingent_Contracts: [SchoolOrg_Contracts]
    Contingent_Internal:  [Contingent_Contracts, SchoolOrg_Contracts]

    Timetable_Contracts: [SchoolOrg_Contracts]
    Timetable_Internal:  [Timetable_Contracts, SchoolOrg_Contracts]

    Journal_Contracts: [SchoolOrg_Contracts, Contingent_Contracts, Timetable_Contracts]
    Journal_Internal:  [Journal_Contracts, SchoolOrg_Contracts, Contingent_Contracts, Timetable_Contracts]

    Clubs_Contracts: [SchoolOrg_Contracts, Contingent_Contracts, Journal_Contracts]
    Clubs_Internal:  [Clubs_Contracts, SchoolOrg_Contracts, Contingent_Contracts, Journal_Contracts]
```

По тому же шаблону создаются:
- `tools/deptrac/modules-commerce.yaml`: `Billing_{Contracts,Internal}`, `Marketplace_{Contracts,Internal}` (`Marketplace_Internal: [Marketplace_Contracts, Billing_Contracts]`, `Billing_Internal: [Billing_Contracts]`);
- `tools/deptrac/modules-content.yaml`: `Library_{Contracts,Internal}`, `ContentStudio_{Contracts,Internal}`, `Tutoring_{Contracts,Internal}`;
- `tools/deptrac/modules-community.yaml`: `Social_{Contracts,Internal}`, `Messenger_{Contracts,Internal}` (не забыть `modules/community/Messenger/integrations/transcript/src` в `paths`, если там есть классы `Messenger\*`).

#### Ratchet-файл `tools/deptrac/modules-baseline.yaml`
- Содержит **только** существующие на коммите `6503d7ba6` (после `T16`) кросс-модульные нарушения в формате `deptrac.skip_violations` (в т.ч. 15–20 существующих импортов `Domain\Models\*` + легитимные `SchoolOrgServiceProvider::WIRE_HANDLERS` — либо разрешить константу `WIRE_HANDLERS` / зафиксировать точные пары через `deptrac analyse --formatter=baseline` и свести в один `modules-baseline.yaml`!).
- **Запрет роста ratchet:** `tools/tests/module-boundary-ratchet.php` запускает Deptrac по всем 4 конфигам (`modules-school.yaml`, `modules-commerce.yaml`, `modules-content.yaml`, `modules-community.yaml`), проверяет exit code `0`, а также **негативный тест**: временно (во временной копии/фикстуре) подкладывает новый кросс-модульный импорт `Domain\Models` и подтверждает, что Deptrac **падает (exit != 0)**!
- Подключить прогон всех 4 конфигов в `tools/bin/gate:275` (шаг `deptrac`) и убедиться, что `tools/tests/gate-check-selection.sh` остаётся зелёным.

### 2.2. Включение Larastan `NoImplicitQueryBuilderCall` в `tools/bin/isolation`

> **КРИТИЧНО:** legacy-файл `phpstan.neon` в корне репозитория **НЕ используется** в CI и в `tools/bin/gate`! Реальный PHPStan-конфиг генерируется динамически в **`tools/bin/isolation:112-116`**!

В `tools/vendor/larastan/larastan/extension.neon:84-85`:
```neon
conditionalTags:
    Larastan\Larastan\Rules\NoImplicitQueryBuilderCallRule:
        phpstan.rules.rule: %noImplicitQueryBuilderCall%
```
Поэтому в `tools/bin/isolation:112-116` добавить параметр `noImplicitQueryBuilderCall: true`:
```php
$neon = "includes:\n    - {$root}/tools/vendor/larastan/larastan/extension.neon\nparameters:\n    level: {$level}\n    tmpDir: {$work}/phpstan-tmp\n"
    ."    noImplicitQueryBuilderCall: true\n"
    ."    reportUnmatchedIgnoredErrors: false\n    treatPhpDocTypesAsCertain: false\n"
    ."    bootstrapFiles:\n        - {$work}/bootstrap.php\n    scanDirectories:\n"
    .implode('', array_map(static fn (string $p): string => "        - {$p}\n", $paths))."    paths:\n"
    .implode('', array_map(static fn (string $p): string => "        - {$p}\n", $paths));
```
> **Важно:** прогнать `tools/bin/isolation` по всем сервисам, чтобы убедиться, что включение `noImplicitQueryBuilderCall: true` не ломает текущий чистый код (если есть реальные вызовы `Model::where(...)` вместо `Model::query()->where(...)`, либо исправить их в рамках соответствующих задач, либо при ненулевых legacy-вхождениях проверить точную причину — цель: `NoImplicitQueryBuilderCallTest.php` доказывает, что новый `Model::where(...)` гарантированно отлавливается правилом и проваливает `isolation-gate.php`!).

### 2.3. Усиление ShipMonk `composer-dependency-analyser` в `tools/bin/isolation:188-247`

В `tools/bin/isolation:195-211`:
1. В `Configuration` явно включить проверку **dev-зависимостей и неиспользуемых/теневых пакетов** (при этом сохранив точечный self-ignore `ErrorType::SHADOW_DEPENDENCY` только для самого пакета `$m['name']`, как в `L206-207`):
   - Добавить явную проверку `->enableAnalysisOfUnusedDevDependencies()` (если анализируются и dev-секции, но так как `L196` отбрасывает `autoload-dev`/`require-dev` для production-аудита — включить строгий режим: **`->disableReportingUnmatchedIgnores()` НЕ ставить**, чтобы `unused-ignore` продолжал ловиться, и добавить `->setFileExtensions(['php'])`, plus проверять в `tools/tests/isolation-gate.php`, что в отчёте `dependency_analyser[$module]` **не пропущены** ключи `shadow dependencies`, `unused dependencies`, `unknown classes` и нет `error`!).
   - Также расширить `tools/bin/isolation:189` так, чтобы ShipMonk дополнительно проверял **перенос запрещённых `require`-пакетов** (например, запрет `edufy/contingent` в `SchoolOrg` и любых `shadow-dependency` из соседних модулей одного сервиса!).
2. Создать `tools/tests/static-arch/NoImplicitQueryBuilderCallTest.php` (проверяет, что сгенерированный `tools/bin/isolation` `phpstan.neon` содержит `noImplicitQueryBuilderCall: true` и что фикстура с `Model::where('id', 1)` стабильно репортится с `larastan.noImplicitQueryBuilderCall` / ненулевым `other_errors`).

---

## Часть III. Блокирующий `oasdiff` N/N-1 Contract Gate (`T40`)

### 3.1. Зачем нужен `oasdiff` поверх `tools/bin/contracts compat`

`tools/bin/contracts export` генерирует `contracts/<owner>/http/v1/openapi.generated.json` для всех 12 owner-сервисов (`ai`, `commerce`, `community`, `content`, `files`, `government`, `identity`, `moderation`, `notifications`, `platform`, `public`, `school`).
Встроенный `tools/bin/contracts compat` проверяет Edufy-специфичные JSON-схемы; **`oasdiff breaking`** добавляет независимую индустриальную проверку OpenAPI 3.1 N/N-1 обратной совместимости (удалённые операции/поля, сужение enum, изменение типов/обязательности параметров, изменение HTTP-статусов).

### 3.2. Пиннинг бинарника `architecture/manifests/oasdiff-tool.json`

Никаких `curl ... | sh` или `:latest` в CI! Создать `architecture/manifests/oasdiff-tool.json`:

```json
{
  "schema_version": 1,
  "tool": "oasdiff",
  "version": "1.11.7",
  "release_url_template": "https://github.com/oasdiff/oasdiff/releases/download/v{version}/oasdiff_{version}_{os}_{arch}.tar.gz",
  "archives": {
    "linux_amd64": {
      "filename": "oasdiff_1.11.7_linux_amd64.tar.gz",
      "sha256": "<EXACT_VERIFIED_SHA256_HEX>"
    },
    "linux_arm64": {
      "filename": "oasdiff_1.11.7_linux_arm64.tar.gz",
      "sha256": "<EXACT_VERIFIED_SHA256_HEX>"
    }
  }
}
```
> **ОБЯЗАТЕЛЬНО для Codex в `T40`:** перед коммитом заполнить реальные, проверенные `sha256` выбранной стабильной версии `oasdiff` (проверить из официального `checksums.txt` релиза `oasdiff/oasdiff` или `sha256sum` скачанного архива; никаких placeholder-строк!).

### 3.3. Скрипт `tools/bin/lib/oasdiff-check.sh`

Контракт вызова:
```bash
bash tools/bin/lib/oasdiff-check.sh --base-dir=<base_contracts_dir> [--head-dir=contracts] [--bin=<path_to_oasdiff>]
```

#### Обязательные правила поведения (fail-closed)
1. **Поиск/загрузка `oasdiff` с проверкой SHA-256:**
   - Если передан `--bin=<path>` или env `EDUFY_OASDIFF_BIN` — использовать его (проверив `test -x`).
   - Иначе искать кэшированный бинарник `storage/hybrid/tools/bin/oasdiff-<version>` (соответствующий `architecture/manifests/oasdiff-tool.json`).
   - Если бинарника нет и сеть разрешена — скачать архив по `release_url_template`, **обязательно сверить `sha256sum`** с `architecture/manifests/oasdiff-tool.json` (при несовпадении — удалить файл и выйти с кодом `1`!), распаковать `oasdiff` в `storage/hybrid/tools/bin/oasdiff-<version>`.
   - Если бинарник недоступен (например, offline без кэша) → **fail-closed `exit 1`** (никогда не делать silent `skip`!).
2. **Обход всех 12 сервисов (`contracts/*/http/v1/openapi.generated.json`):**
   - Для каждого `<owner>` из `<base-dir>/*/http/v1/openapi.generated.json`:
     - Если файл удалён в `<head-dir>` → **FAIL (exit 1)** (удаление всего OpenAPI контракта сервиса — breaking change!).
     - Если содержимое base и head побайтово идентично (`cmp -s`) → быстрый pass без вызова `oasdiff`.
     - Иначе выполнить:
       ```bash
       "$oasdiff_bin" breaking "$base_spec" "$head_spec" --fail-on ERR --format text
       ```
     - Любой ненулевой exit code → печатать понятный отчёт по `<owner>` и завершать с `exit 1`.
   - Новый сервис, появившийся только в `<head-dir>` (отсутствующий в `<base-dir>`), допускается (это аддитивное изменение), но его `openapi.generated.json` проверяется на валидность (`oasdiff breaking "$head_spec" "$head_spec"`).
3. **Корректная обработка `merge-base`:**
   - В `tools/bin/gate:260-266` внутри функции `contracts()`: `$base` уже является `git merge-base HEAD "$upstream"` (или явно переданным `<base>`), а `storage/hybrid/gate/$RUN/contracts-base` уже распакован через `git archive "$base" contracts`. Добавить сразу после `contracts compat`:
     ```bash
     && bash tools/bin/lib/oasdiff-check.sh --base-dir="$nb" --head-dir=contracts
     ```
   - В `.github/workflows/tests.yml` в job `contracts` (`L452-454`):
     - Проверить как готовится `storage/hybrid/ci/contracts-base`: убедиться, что для `pull_request` используется `git merge-base "$PR_BASE" HEAD` (а не просто HEAD целевой ветки, которая могла уйти вперёд и внести ложные breaking-diffs!), а для `push` — `BEFORE` (если предок `HEAD`).
     - Кэшировать `storage/hybrid/tools/bin` через `actions/cache` по ключу `oasdiff-${{ runner.os }}-${{ hashFiles('architecture/manifests/oasdiff-tool.json') }}`.
     - Добавить блокирующий шаг сразу после `contracts compat`:
       ```yaml
       - name: OpenAPI 3.1 breaking-change check (oasdiff N/N-1)
         run: bash tools/bin/lib/oasdiff-check.sh --base-dir=storage/hybrid/ci/contracts-base --head-dir=contracts
       ```
     - В `tools/tests/ci-gate.php` и `tools/tests/ci-negatives.sh`: убедиться, что `contracts` остаётся в `REQUIRED`, и `ci-negatives.sh` проверяет, что `oasdiff-check.sh` подключён в `.github/workflows/tests.yml` и без `continue-on-error: true`!

### 3.4. Тест `tools/tests/oasdiff-gate.sh` (`T40`)

Создать `tools/tests/oasdiff-gate.sh`:
1. Проверяет схему и валидность `architecture/manifests/oasdiff-tool.json` (реальные 64-hex `sha256`, без placeholder-ов).
2. **Позитивный тест (аддитивное расширение):** во временной копии `contracts/school/http/v1/openapi.generated.json` добавляет новый опциональный query/body параметр или новый endpoint → `oasdiff-check.sh` возвращает **exit 0**.
3. **Негативный тест #1 (breaking change — удаление обязательного поля ответа / удаление operation):** удаляет путь или поле ответа в `head` → `oasdiff-check.sh` возвращает **exit != 0** и печатает breaking-диагностику.
4. **Негативный тест #2 (удаление всего `openapi.generated.json` сервиса):** удаляет `contracts/school/http/v1/openapi.generated.json` в `head` → `oasdiff-check.sh` возвращает **exit != 0**.
5. **Негативный тест #3 (битый checksum):** подкладывает неверный `sha256` во временный манифест → скрипт отказывается запускать непроверенный бинарник (`exit != 0`).

---

## Чеклист ловушек ревьюера (`S13`)

- [ ] `T16`: `"edufy/contingent"` полностью удалён из `require` в `modules/school/SchoolOrg/composer.json` (остаётся только в `require-dev` для фикстурных тестов), и `grep -rn 'Contingent\\' modules/school/SchoolOrg/src/` возвращает 0 строк.
- [ ] `T16`: `tools/tests/school-module-dag.php` доказывает строгий ациклический DAG `require` в сервисе `school`; `php tools/bin/workspace check` проходит без ошибок `W9`.
- [ ] `T16`: `ContingentServiceProvider` привязывает все 3 адаптера (`ClassRosterAdapter`, `SchoolAudienceAdapter`, `SchoolMembershipAdapter`) к `SchoolOrg\Contracts\*`, при этом существующие `Contingent\Contracts\*` для остальных модулей не сломаны.
- [ ] `T16`: Проверены **оба** прогона `SchoolOrg` (`unit` + `integration`) и `Contingent` (`integration`), включая `AttendanceReportRosterTest.php`.
- [ ] `T30`: Созданы все 4 горизонтальных конфига (`modules-{school,commerce,content,community}.yaml`) + `modules-baseline.yaml`, и негативный тест `module-boundary-ratchet.php` подтверждает падение при добавлении нового кросс-модульного `Domain\Models` импорта.
- [ ] `T30`: `noImplicitQueryBuilderCall: true` включён именно в генерируемом конфиге `tools/bin/isolation:112` (а НЕ в legacy root `phpstan.neon`!), и подтверждён негативным тестом `NoImplicitQueryBuilderCallTest.php`.
- [ ] `T40`: `architecture/manifests/oasdiff-tool.json` содержит реальные 64-hex SHA-256 checksums, без `latest` и без unverified curl.
- [ ] `T40`: `oasdiff-check.sh` встроен в `tools/bin/gate` (шаг `contracts`) и в `.github/workflows/tests.yml` (job `contracts`, без `continue-on-error`), используя `merge-base`, и падает fail-closed при breaking-изменении или недоступном бинарнике.
