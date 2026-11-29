---
id: T30
slug: module-boundary-ratchets
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S13]
audits: [BOUND]
evidence: plan/core-ench/evidence/T30.json
log_dir: storage/hybrid/modernization/T30
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T30: Горизонтальный Deptrac per-module + baseline ratchet, Larastan `NoImplicitQueryBuilderCall` и усиление ShipMonk

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. В `tools/bin/gate:275` запускается **только** `tools/deptrac/layers.yaml` (`tools/deptrac/layers.yaml:1-26`), который проверяет вертикальные слои (`Domain`, `Application`, `Infrastructure`, `Presentation`), но полностью слеп к **горизонтальным** кросс-модульным утечкам внутри 4 многомодульных сервисов (`school`: 5 модулей, `commerce`: 2 модуля, `content`: 3 модуля, `community`: 2 модуля). Новый импорт `ModuleA -> ModuleB\Domain\Models\SomeModel` не блокируется никаким статическим гейтом (на коммите `6503d7ba6` уже накопилось ~20 legacy-утечек `Domain\Models`).
2. В `tools/bin/isolation:112-116` динамически генерируемый `phpstan.neon` (единственный PHPStan-конфиг, реально исполняемый в `tools/bin/isolation` и CI — корневой `phpstan.neon` не используется!) не включает параметр `noImplicitQueryBuilderCall: true` из `tools/vendor/larastan/larastan/extension.neon:84-85,450`. В результате вызовы вида `Model::where(...)` вместо явного `Model::query()->where(...)` проходят незамеченными.
3. В `tools/bin/isolation:188-247` запуск ShipMonk `composer-dependency-analyser` не фиксирует явные расширения и не имеет в `tools/tests/isolation-gate.php` жёсткой проверки на отсутствие пропущенных категорий нарушений (`shadow dependencies`, `unused dependencies`, `unknown classes`) и на запрет теневых зависимостей от соседних модулей того же сервиса (включая регрессию разрыва цикла `SchoolOrg -> Contingent` из `T16`).

### Цель задачи
1. Создать 4 горизонтальных per-module конфига Deptrac (`tools/deptrac/modules-school.yaml`, `modules-commerce.yaml`, `modules-content.yaml`, `modules-community.yaml`) и единый ratchet-файл `tools/deptrac/modules-baseline.yaml`, фиксирующий только существующие нарушения и блокирующий **любое новое** кросс-модульное обращение в обход `*\Contracts\*`.
2. Подключить прогон всех 4 горизонтальных конфигов Deptrac в `tools/bin/gate` (шаг `deptrac`, `L275`), не сломав `tools/tests/gate-check-selection.sh`, и доказать работу ratchet негативным тестом `tools/tests/module-boundary-ratchet.php`.
3. Включить `noImplicitQueryBuilderCall: true` именно в генерируемом `phpstan.neon` внутри `tools/bin/isolation:112-116`, усилить ShipMonk `composer-dependency-analyser` (`L188-247`) и подтвердить это тестами `tools/tests/static-arch/NoImplicitQueryBuilderCallTest.php` и `tools/tests/isolation-gate.php`.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая разрыв цикла `SchoolOrg <-> Contingent` (`T16`) и генерацию `ast-facts` (`T14`, `T17`).

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5.
2. `plan/core-ench/specs/S13-module-boundaries-and-static-gates.md` — Часть II (`2.1` горизонтальный per-module Deptrac и `modules-baseline.yaml`, `2.2` `NoImplicitQueryBuilderCall` в `tools/bin/isolation`, `2.3` усиление ShipMonk `composer-dependency-analyser`) и чеклист ловушек ревьюера.
3. `plan/core-ench/decisions.md` — `D10`.
4. Файлы `read_scope`:
   - `tools/deptrac/layers.yaml`
   - `deptrac.yaml`
5. Изменяемые файлы:
   - `tools/bin/gate` (`L250-290`)
   - `tools/bin/isolation` (`L95-279`)
   - `tools/tests/isolation-gate.php`
   - `tools/tests/gate-check-selection.sh`
   - Дополнительно сверить `tools/vendor/larastan/larastan/extension.neon:84-85,450` и `tools/tests/static-arch/run.php` (только чтение).

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `tools/bin/gate`
- `tools/bin/isolation`
- `tools/tests/isolation-gate.php`
- `tools/tests/gate-check-selection.sh`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `tools/deptrac/modules-school.yaml`
- `tools/deptrac/modules-commerce.yaml`
- `tools/deptrac/modules-content.yaml`
- `tools/deptrac/modules-community.yaml`
- `tools/deptrac/modules-baseline.yaml`
- `tools/tests/module-boundary-ratchet.php`
- `tools/tests/static-arch/NoImplicitQueryBuilderCallTest.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T30.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `tools/deptrac/layers.yaml`
- `deptrac.yaml`

### Не трогать / Out-of-Scope
- Корневой legacy `phpstan.neon` (он не используется CI и не входит в `write_scope`!).
- `tools/deptrac/layers.yaml` и `tools/deptrac/baseline.yaml` (вертикальные слои не модифицируются).
- Бизнес-код модулей (не «чинить попутно» существующие legacy-нарушения за пределами `write_scope` — они фиксируются в `modules-baseline.yaml` как ratchet!).
- `tools/bin/lib/oasdiff-check.sh` и `.github/workflows/tests.yml` (`oasdiff` gate выполняется в `T40`).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать 4 горизонтальных конфига Deptrac (`modules-{school,commerce,content,community}.yaml`)
Создать файлы строго по `S13` §2.1 с `imports: [modules-baseline.yaml]` и `exclude_files: ['#/tests/#', '#/database/#', '#/vendor/#']`:
1. `tools/deptrac/modules-school.yaml` (`paths: ['../../modules/school']`):
   - Слои для каждого из 5 модулей: `<M>_Contracts` (`^<M>\\Contracts\\.*`) и `<M>_Internal` (`^<M>\\(?!Contracts\\).*`) для `SchoolOrg`, `Contingent`, `Timetable`, `Journal`, `Clubs`.
   - `ruleset`:
     - `SchoolOrg_Contracts: []`, `SchoolOrg_Internal: [SchoolOrg_Contracts]` (строго корень DAG после `T16`!)
     - `Contingent_Contracts: [SchoolOrg_Contracts]`, `Contingent_Internal: [Contingent_Contracts, SchoolOrg_Contracts]`
     - `Timetable_Contracts: [SchoolOrg_Contracts]`, `Timetable_Internal: [Timetable_Contracts, SchoolOrg_Contracts]`
     - `Journal_Contracts: [SchoolOrg_Contracts, Contingent_Contracts, Timetable_Contracts]`, `Journal_Internal: [Journal_Contracts, SchoolOrg_Contracts, Contingent_Contracts, Timetable_Contracts]`
     - `Clubs_Contracts: [SchoolOrg_Contracts, Contingent_Contracts, Journal_Contracts]`, `Clubs_Internal: [Clubs_Contracts, SchoolOrg_Contracts, Contingent_Contracts, Journal_Contracts]`
2. `tools/deptrac/modules-commerce.yaml` (`paths: ['../../modules/commerce']`):
   - Слои `Billing_{Contracts,Internal}` и `Marketplace_{Contracts,Internal}`.
   - `ruleset`: `Billing_Contracts: []`, `Billing_Internal: [Billing_Contracts]`, `Marketplace_Contracts: [Billing_Contracts]`, `Marketplace_Internal: [Marketplace_Contracts, Billing_Contracts]`.
3. `tools/deptrac/modules-content.yaml` (`paths: ['../../modules/content']`):
   - Слои `Library_{Contracts,Internal}`, `ContentStudio_{Contracts,Internal}`, `Tutoring_{Contracts,Internal}`.
   - `ruleset`: каждый модуль видит свой `Contracts` и разрешённые `Contracts` соседей согласно `modules/content/*/composer.json` (никаких кросс-модульных `*_Internal`!).
4. `tools/deptrac/modules-community.yaml` (`paths: ['../../modules/community']` — убедиться, что `Messenger/integrations/transcript/src` также попадает под `../../modules/community`):
   - Слои `Social_{Contracts,Internal}`, `Messenger_{Contracts,Internal}`.
   - `ruleset`: каждый модуль видит свой `Contracts` и разрешённые `Contracts` соседа согласно `modules/community/*/composer.json` (никаких кросс-модульных `*_Internal`!).

### Шаг 2. Сгенерировать и зафиксировать `tools/deptrac/modules-baseline.yaml`
1. Прогнать `tools/vendor/bin/deptrac analyse --config-file=<file> --formatter=baseline` по каждому из 4 конфигов в контейнере `tools` (либо локальным PHP 8.5, если `tools/vendor` установлен).
2. Свести все **реально существующие** на текущем состоянии (после `T16`) пары в единый `tools/deptrac/modules-baseline.yaml` (`deptrac.skip_violations`), отсортированный детерминированно по ключам классов и целям.
3. Убедиться, что:
   - в `modules-baseline.yaml` нет ни одной пары `SchoolOrg\* -> Contingent\*` (цикл разорван в `T16`!);
   - все 4 запуска `deptrac analyse --config-file=modules-<svc>.yaml --no-progress` завершаются с exit code `0` и `0` незаглушенных нарушений.

### Шаг 3. Подключить горизонтальный Deptrac в `tools/bin/gate`
1. В `tools/bin/gate:274-277` расширить шаг `deptrac`, чтобы после `layers.yaml` последовательно запускались все 4 горизонтальных конфига:
   ```bash
   step deptrac tools --entrypoint bash tools -c 'cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-school.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-commerce.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-content.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-community.yaml --no-progress'
   ```
2. Проверить `tools/tests/gate-check-selection.sh` и при необходимости обновить ожидания проверки шага `deptrac` (не ослабляя существующие проверки выбора сервисов/шагов).

### Шаг 4. Включить `noImplicitQueryBuilderCall: true` и усилить ShipMonk в `tools/bin/isolation`
1. В `tools/bin/isolation:112-116`:
   - Добавить строку `    noImplicitQueryBuilderCall: true\n` в генерируемый `$neon` сразу после `tmpDir: {$work}/phpstan-tmp\n`.
   - Прогнать `php tools/bin/isolation <service>` на репрезентативных сервисах (в частности `school`, `commerce`, `ai`, `files`, `public`), чтобы убедиться, что `larastan.noImplicitQueryBuilderCall` активно и не вызывает непредвиденных сбоев анализатора. Если в кодовой базе обнаружены существующие вызовы `Model::where(...)` (outside `write_scope` `T30`), **НЕ** править бизнес-модули вне `write_scope` и **НЕ** выключать правило глобально — проверьте точный список и при необходимости используйте локальный per-identifier/baseline учёт или остановитесь с `status: "blocked"` с точным перечнем `file:line`, как требует `S00` §2.
2. В `tools/bin/isolation:188-247` (ShipMonk `composer-dependency-analyser`):
   - В `$cfg` (`L206-207`) явно добавить `->setFileExtensions(['php'])` и **НЕ** добавлять `->disableReportingUnmatchedIgnores()` (чтобы `unused-ignore` оставался строгим).
   - Добавить явную детекцию кросс-модульных `shadow dependencies` / `unused dependencies` / `unknown classes` в `$result['dependency_analyser'][$module]`: гарантировать, что в выходном JSON для каждого модуля присутствуют явные числовые счётчики (`shadow dependencies`, `unused dependencies`, `unknown classes`, `exit`) и любые нарушения (`shadow dependencies > 0`, `unused dependencies > 0`, `unknown classes > 0`, `exit !== 0` или наличие ключа `error`) гарантированно приводят к ненулевому exit code `tools/bin/isolation`!
   - Дополнительно проверять в `tools/bin/isolation`, что в `composer.json` `require` модуля `SchoolOrg` отсутствует `edufy/contingent` (и нет взаимных циклов `require` между модулями одного сервиса — fail-closed).

### Шаг 5. Создать `tools/tests/module-boundary-ratchet.php`
Создать автономный PHP-тест `tools/tests/module-boundary-ratchet.php`, который:
1. Запускает Deptrac по всем 4 конфигам (`modules-school.yaml`, `modules-commerce.yaml`, `modules-content.yaml`, `modules-community.yaml`) на реальном дереве репозитория и проверяет exit code `0`.
2. Проверяет, что `tools/deptrac/modules-baseline.yaml` не содержит записей из `SchoolOrg\*` на `Contingent\*`.
3. **Негативный тест ratchet (изолированно во временной директории в `/tmp` или `storage/hybrid/modernization/T30/tmp-*`, удаляемой в `finally` — никогда не мутируя tracked-файлы репозитория!):**
   - Создаёт временный конфиг Deptrac (импортирующий `tools/deptrac/modules-baseline.yaml`) и временный PHP-файл класса `Clubs\Application\RatchetProbe` (или `Marketplace\Application\RatchetProbe`), импортирующий `SchoolOrg\Domain\Models\School` (или `Billing\Domain\Models\Account`) — пару, **отсутствующую** в `modules-baseline.yaml`.
   - Запускает Deptrac и подтверждает **exit code !== 0** и наличие сообщения о нарушении границы (`must not depend on SchoolOrg_Internal` / `Billing_Internal`).
4. Удаляет временную директорию в `finally`.

### Шаг 6. Создать `tools/tests/static-arch/NoImplicitQueryBuilderCallTest.php` и обновить `tools/tests/isolation-gate.php`
1. Создать `tools/tests/static-arch/NoImplicitQueryBuilderCallTest.php` (по конвенции `tools/tests/static-arch/run.php` — предварительно прочитать `tools/tests/static-arch/run.php`, чтобы убедиться в ожидаемой структуре тест-файла!):
   - Проверяет, что исходник `tools/bin/isolation` содержит `noImplicitQueryBuilderCall: true` в шаблоне генерируемого `phpstan.neon`.
   - Запускает PHPStan + `tools/vendor/larastan/larastan/extension.neon` с `noImplicitQueryBuilderCall: true` на изолированной временной фикстуре (класс-наследник `Illuminate\Database\Eloquent\Model` + вызов `FixtureModel::where('id', 1)` vs `FixtureModel::query()->where('id', 1)`):
     - на `FixtureModel::where('id', 1)` подтверждает exit code !== `0` и наличие ошибки `NoImplicitQueryBuilderCall` / `larastan.noImplicitQueryBuilderCall` (или соответствующего сообщения Larastan);
     - на `FixtureModel::query()->where('id', 1)` подтверждает exit code === `0`.
2. Обновить `tools/tests/isolation-gate.php`:
   - Добавить проверку, что генерируемый `phpstan.neon` содержит `noImplicitQueryBuilderCall: true`.
   - Добавить проверку структуры `dependency_analyser[$module]` (явные ключи, отсутствие `error`, ненулевой exit при `shadow dependencies > 0` или `unused dependencies > 0`).

### Шаг 7. Записать `plan/core-ench/evidence/T30.json`
Собрать квитанцию по схеме `S00` §2 (фиксируя число записей в `modules-baseline.yaml` по каждому сервису и результаты обоих негативных тестов).

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Существующий вертикальный Deptrac `tools/deptrac/layers.yaml` + `tools/deptrac/baseline.yaml`.
- Все существующие тесты `tools/tests/static-arch/` (кроме добавления нового `NoImplicitQueryBuilderCallTest.php`).
- Логика выбора сервисов и шагов в `tools/bin/gate`.

### Намеренно обновляется
- `tools/tests/isolation-gate.php`: дополняется проверками `noImplicitQueryBuilderCall: true` и усиленной валидации отчёта ShipMonk `composer-dependency-analyser`.
- `tools/tests/gate-check-selection.sh`: обновляется при необходимости под расширенную команду шага `deptrac` в `tools/bin/gate`.

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T30

# 1. Горизонтальный Deptrac ratchet (позитивные + негативный тест нового Domain\Models импорта)
php tools/tests/module-boundary-ratchet.php \
  2>&1 | tee storage/hybrid/modernization/T30/module-boundary-ratchet.log

# 2. Тесты isolation-gate (PHPStan NoImplicitQueryBuilderCall + ShipMonk)
php tools/tests/isolation-gate.php \
  2>&1 | tee storage/hybrid/modernization/T30/isolation-gate.log

# 3. Статический архитектурный тест NoImplicitQueryBuilderCallTest
php tools/tests/static-arch/run.php \
  2>&1 | tee storage/hybrid/modernization/T30/static-arch.log

# 4. Проверка выбора шагов в tools/bin/gate
bash tools/tests/gate-check-selection.sh \
  2>&1 | tee storage/hybrid/modernization/T30/gate-check-selection.log

# 5. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T30 \
  2>&1 | tee storage/hybrid/modernization/T30/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T30 \
  2>&1 | tee storage/hybrid/modernization/T30/plan-check-evidence.log
```

### Ожидаемые результаты
- Все 6 команд завершаются с exit code `0`, `skipped = 0`.
- `module-boundary-ratchet.php` подтверждает: 4 горизонтальных конфига зелёные на текущем дереве, а инъекция нового кросс-модульного `Domain\Models` импорта проваливает Deptrac.
- `NoImplicitQueryBuilderCallTest.php` подтверждает, что `Model::where(...)` отлавливается, а `Model::query()->where(...)` проходит.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Существующие legacy-нарушения заморожены в `tools/deptrac/modules-baseline.yaml`, поэтому ни одна текущая ветка/модуль не ломается без появления нового нарушения.
  - Изменения касаются исключительно статических гейтов в `tools/` и не затрагивают runtime 14 сервисов.
- **Безопасный откат:**
  - Откат коммита `T30` возвращает прежний `tools/bin/gate` и `tools/bin/isolation` без последствий для БД, контрактов или рантайма.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T30.json` (`reviewer_traps_verified`):

- [ ] Созданы все 4 горизонтальных конфига (`modules-school.yaml`, `modules-commerce.yaml`, `modules-content.yaml`, `modules-community.yaml`) + `modules-baseline.yaml`, и в `modules-baseline.yaml` нет ни одного нарушения `SchoolOrg -> Contingent`.
- [ ] Все 4 горизонтальных конфига Deptrac реально вызываются в `tools/bin/gate` на шаге `deptrac`.
- [ ] Негативный тест в `tools/tests/module-boundary-ratchet.php` запускает реальный Deptrac на временной фикстуре с новым кросс-модульным `Domain\Models` импортом и подтверждает exit code !== `0`.
- [ ] `noImplicitQueryBuilderCall: true` добавлен именно в генерируемый конфиг в `tools/bin/isolation:112` (а НЕ в legacy корневой `phpstan.neon`), и подтверждён негативным тестом `NoImplicitQueryBuilderCallTest.php`.
- [ ] ShipMonk в `tools/bin/isolation` сохраняет строгую проверку `unused-ignore` (нет `disableReportingUnmatchedIgnores()`) и fail-closed на `shadow dependencies`, `unused dependencies`, `unknown classes`.
- [ ] Временные фикстурные файлы тестов гарантированно удаляются в `finally` и не загрязняют рабочее дерево.
- [ ] `git diff --name-only` строго внутри `write_scope` `T30` (не затронуты `GEN`-файлы и бизнес-модули).
