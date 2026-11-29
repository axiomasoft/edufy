---
id: T14
slug: phpstan-ast-fact-production
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S14]
audits: [CTX, BOUND]
evidence: plan/core-ench/evidence/T14.json
log_dir: storage/hybrid/modernization/T14
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T14: Пять PHPStan 2.3 Collectors → детерминированный `architecture/generated/ast-facts/<service>.json`

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` анализ графа вызовов, wire-обработчиков, контейнерных биндингов и доступа к таблицам опирается на хрупкие regex-парсеры (`tools/bin/capabilities:169,190,253`) и имеет три структурных дефекта:

1. **Regex-слепота на замыканиях и захваченных переменных:** в `modules/ai/AiCore/src/AiCoreServiceProvider.php:454-471` обработчик `ai.runs.decide` зарегистрирован как `fn ($request) => DB::transaction(fn () => $runs->decide($request))` с захваченной переменной `$runs = $this->app->make(RunsHandlers::class)`. Регулярные выражения не могут разрешить `$runs->decide` и теряют ребро к `RunsHandlers::decide`, `authorizeDecide`, `revalidateDecide`.
2. **Невидимость условных и Unavailable-привязок контейнера:** `AiCoreServiceProvider.php:488-525` (`registerUnavailableAdapters`) биндит порты (`ConsentService`, `SchoolMembershipReader`, `StudentAgeReader`) через замыкания с ветвлением live vs `Unavailable`; без AST/типизированного анализа невозможно точно классифицировать `live_only` vs `unavailable_only` vs `conditional_live_or_unavailable`.
3. **Пропуск BFF-кода в `tools/bin/isolation:96-99`:** условие `if (($service['app_providers'] ?? []) !== [] && is_dir($app.'/src'))` анализирует только `apps/<service>/src/`, полностью пропуская `apps/student/app/Workspace/AssistedProcessController.php:1-327` (327 строк продового кода Student BFF).

**Цель задачи:** реализовать 5 типизированных PHPStan 2.3 Collectors + единое main-process правило `ExportAstFactsRule` (через `CollectedDataNode`), конфигурацию `tools/phpstan/ast-facts.neon`, библиотеку `tools/bin/lib/ast-facts.php` с детерминированными fingerprints и fail-closed политикой публикации, расширить `tools/bin/isolation` на `apps/<service>/app/` и `--emit-ast-facts`, добавить PSR-4 autoload в `tools/composer.json` и подтвердить всё тестами `tools/tests/ast-facts.php` и `tools/tests/isolation-gate.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D10` (PHPStan AST Facts).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S14-ast-facts.md`: §1–§6 (архитектура `CollectedDataNode`, PSR-4 autoload, `ast-facts.neon`, покрытие `apps/student/app/`, полная спецификация всех 5 коллекторов, нормализация vendor-зеркал, `fingerprints`, JSON schema, CLI `--emit-ast-facts` и чеклист ревьюера).
- Из `read_scope` и `modify`:
  - `tools/bin/isolation` (`L75-186`)
  - `tools/composer.json` (`L1-26`)
  - `tools/tests/isolation-gate.php` (`L1-73`)
  - `tools/bin/capabilities`
  - `modules/ai/AiCore/src/AiCoreServiceProvider.php` (`L451-525`)
  - `apps/student/app/Workspace/AssistedProcessController.php` (`L1-60`)

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T14`):

### Разрешено изменять (`modify`)
- `tools/bin/isolation`
- `tools/composer.json`
- `tools/tests/isolation-gate.php`

### Разрешено создавать (`create`)
- `tools/phpstan/ast-facts.neon`
- `tools/phpstan/Collectors/WireHandlerBindingCollector.php`
- `tools/phpstan/Collectors/ContainerPortBindingCollector.php`
- `tools/phpstan/Collectors/EloquentTableAccessCollector.php`
- `tools/phpstan/Collectors/CallEdgeCollector.php`
- `tools/phpstan/Collectors/CapabilityUseCollector.php`
- `tools/phpstan/Rules/ExportAstFactsRule.php`
- `tools/bin/lib/ast-facts.php`
- `tools/tests/ast-facts.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T14.json`

### Область чтения (`read_scope`)
- `tools/bin/capabilities`
- `modules/ai/AiCore/src/AiCoreServiceProvider.php`
- `apps/student/app/Workspace/AssistedProcessController.php`

### Не трогать / Out-of-Scope
- `tools/composer.lock` (не добавлять новые пакеты в `tools/composer.json` — добавлять только секцию `autoload.psr-4` и выполнить `composer -d tools dump-autoload`, который обновляет только gitignored `tools/vendor/autoload.php`).
- `tools/bin/capabilities`, `tools/bin/context-pack`, `tools/bin/ctx`, `tools/bin/impact` (перевод потребителей на `ast-facts` выполняется в `T24` и `T32`).
- `NoImplicitQueryBuilderCall` в `tools/bin/isolation` и горизонтальный Deptrac (это задача `T30`).
- Любые файлы из `plan/core-ench/inventory/generated-files.json` и `architecture/generated/ast-facts/` в рабочем дереве (в `T14` тестовые артефакты `ast-facts` пишутся строго в `storage/hybrid/modernization/T14/`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Настроить PSR-4 autoload в `tools/composer.json` и создать `tools/phpstan/ast-facts.neon`
1. В `tools/composer.json` добавить секцию:
   ```json
   "autoload": {
       "psr-4": {
           "EdufyTools\\PhpStan\\": "phpstan/"
       }
   }
   ```
   Выполнить `composer -d tools dump-autoload` (убедиться через `git status`, что `tools/composer.lock` не изменён).
2. Создать `tools/phpstan/ast-facts.neon` точно по `S14` §1.3 (`parametersSchema` + `parameters` для `edufyAstFacts.{service, outputPath, repoRoot, vendorMirrorMap}`, регистрация 5 коллекторов с тегом `phpstan.collector` и `ExportAstFactsRule` с тегом `phpstan.rules.rule`).

### Шаг 2. Реализовать 5 PHPStan 2.3 Collectors (строго без дискового IO!)
Ни один Collector не имеет права открывать/писать файлы — каждый возвращает только JSON-сериализуемый массив данных (или `null`):
1. **`tools/phpstan/Collectors/WireHandlerBindingCollector.php`** (по `S14` §3.1):
   - Вешается на `MethodCall` для `HandlerRegistry::bind(...)`.
   - Извлекает `operation_id` через `getConstantStrings()` (при динамическом аргументе фиксирует `gap`).
   - Отображает позиционные и именованные слоты (`handler`, `authorizer`/`authorize`, `preparer`/`prepare`, `revalidator`/`revalidate`, `observeReplay`).
   - Внутри замыканий рекурсивно разрешает вызовы через `$scope->getType($call->var)->getObjectClassNames()` (включая захваченные переменные `$runs`, `$requests`, вложенные `DB::transaction(...)` с записью `wrapped_in: ["DB::transaction"]`, и inline `$this->app->make(X::class)->m()`).
   - Гарантирует точное разрешение `ai.runs.decide` → `AiCore\Presentation\Internal\RunsHandlers::{decide, authorizeDecide, revalidateDecide}`.
2. **`tools/phpstan/Collectors/ContainerPortBindingCollector.php`** (по `S14` §3.2):
   - Вешается на `MethodCall` для `bind`, `bindIf`, `singleton`, `singletonIf`, `scoped`, `scopedIf` на `Illuminate\Contracts\Container\Container`.
   - Поддерживает class-string и `Closure`/`ArrowFunction` (обходит `New_` и return-типы замыкания).
   - Классифицирует `binding_kind`: `live_only`, `unavailable_only`, `conditional_live_or_unavailable`, `unresolved` (при `unresolved` пишет gap).
3. **`tools/phpstan/Collectors/EloquentTableAccessCollector.php`** (по `S14` §3.3):
   - Извлекает таблицы Eloquent-моделей (`Illuminate\Database\Eloquent\Attributes\Table`, `protected $table`, `getTable()`), фиксируя `gap` если имя таблицы не литерально.
   - Извлекает обращения `DB::table('...')`, `$connection->table('...')`, `Schema::table('...')` (`kind: "query_builder"`) и `DB::select/insert/update/delete/statement(...)` (`kind: "raw_sql"`). Динамический аргумент `DB::table($var)` фиксируется в `gaps`.
4. **`tools/phpstan/Collectors/CallEdgeCollector.php`** (по `S14` §3.4):
   - Собирает ребра `{from, to, kind, commit_boundary, line}` для `MethodCall`, `StaticCall`, `New_` в production-коде.
   - Помечает `commit_boundary: true` на `DB::transaction(...)` / `->transaction(...)`.
   - Распознаёт FSM-переходы (`->fire(edge: ...)`, `new NamedTransition(...)`, `new NamedCreationTransition(...)`) и `OwnerAdmission::resolve(..., T::class)` / `app(T::class)`.
5. **`tools/phpstan/Collectors/CapabilityUseCollector.php`** (по `S14` §3.5):
   - Собирает `OwnerAdmission::require('<id>')`, `ServiceCatalog::requireCapability('<id>')` (`kind: "owner_require"`) и `new CapabilityUnavailable('<id>', ...)` / `CapabilityUnavailable::for('<id>', ...)` (`kind: "unavailable_throw"`). Нелитеральные ID фиксируются в `gaps`.

### Шаг 3. Реализовать `ExportAstFactsRule.php` (main process, `CollectedDataNode`)
В `tools/phpstan/Rules/ExportAstFactsRule.php`:
1. `implements Rule<CollectedDataNode>`, `getNodeType(): string` → `CollectedDataNode::class`.
2. Если `$this->outputPath === ''`, возвращает `[]` (не активирован).
3. Собирает данные всех 5 коллекторов из `$node->get(...)`.
4. **Строгая нормализация путей (`S14` §4.1):** преобразует каждый путь через `$this->vendorMirrorMap` и `$this->repoRoot` в workspace-relative (`modules/<service>/<Module>/...` или `apps/<service>/...`). Если после нормализации путь начинается с `/` или содержит `/vendor/edufy/`, бросает `RuntimeException` (fail-closed!).
5. Детерминированно сортирует все 5 массивов (`wire_handlers`, `container_bindings`, `table_accesses`, `call_edges`, `capability_uses`) и `gaps` по стабильным композитным ключам (никаких timestamp/PID/случайных порядков).
6. Атомарно записывает staging JSON (`tmp` + `rename`) в `$this->outputPath` и возвращает `[]` (0 PHPStan-ошибок, чтобы не ломать `other_errors === 0` в `isolation-gate.php`).

### Шаг 4. Реализовать `tools/bin/lib/ast-facts.php` и обновить `tools/bin/isolation`
1. В `tools/bin/lib/ast-facts.php`:
   - `astFactsFingerprints(string $root, string $service): array` — вычисляет `sources_sha256`, `config_sha256`, `vendor_sha256` точно по `S14` §4.2 (за `< 15 ms` без PHPStan и Laravel).
   - `astFactsFreshness(string $root, string $service, ?string $factsPath = null): array` — сверяет текущие хеши с сохранённым JSON.
   - `buildVendorMirrorMap(string $root, array $serviceMeta): array` — строит карту зеркал `apps/<service>/vendor/edufy/<pkg>/` → `modules/<service>/<Module>/` + `apps/<service>/src/` + `apps/<service>/app/`.
   - `finalizeAstFacts(array $staging, array $runMeta, string $destination, bool $allowPartial = false): array` — собирает финальный документ `schema_version: "edufy.ast-facts.v1"` (`S14` §4.3). **Fail-closed правило:** если `phpstan_exit !== 0` или `general_errors !== []` или `staging` отсутствует, выставляет `coverage.status = "partial"` и при `$allowPartial === false` отказывается публиковать файл как `"complete"` (возвращает ошибку / `exit 1`).
2. В `tools/bin/isolation`:
   - Подключить `tools/bin/lib/ast-facts.php`.
   - Исправить сбор путей (`L96-99`): для сервисов с `app_providers !== []` или `kind === 'bff'` включать в `paths` и `scanDirectories` все PSR-4 директории `apps/<service>/composer.json` и `$app.'/app'` (если там есть `.php` файлы — покрывает `apps/student/app/Workspace/AssistedProcessController.php`!).
   - Подключить `tools/phpstan/ast-facts.neon` в генерируемый временный `phpstan.neon`, передав `edufyAstFacts` параметры (`service`, `outputPath` на staging-файл, `repoRoot`, `vendorMirrorMap`).
   - Добавить CLI-опции `--emit-ast-facts[=<path>]` и `--allow-partial` (при обычном запуске `isolation` сохраняет факты в `<out>/<service>.ast-facts.json`).
   - Для `admin` BFF (0 модулей, 0 `app_providers`, 0 PHP-файлов в `src/`/`app/`) генерировать минимальный валидный `ast-facts/admin.json` (`coverage.status = "complete"`, `scanned_php_files = 0`, `kind = "bff_empty"`), сохраняя `phpstan === null` в основном отчёте `isolation`, чтобы `tools/tests/isolation-gate.php:41-44` оставался зелёным!

### Шаг 5. Обновить `tools/tests/isolation-gate.php` и создать `tools/tests/ast-facts.php`
1. В `tools/tests/isolation-gate.php`: сохранить все существующие проверки (`other_errors === 0`, `admin` без `app_providers`) и добавить проверку, что запуск `isolation` формирует валидный staging/output `ast-facts`.
2. Создать `tools/tests/ast-facts.php` (пишет все временные артефакты строго в `storage/hybrid/modernization/T14/`):
   - Запускает `tools/bin/isolation ai --emit-ast-facts=storage/hybrid/modernization/T14/ai-run1.json` и проверяет:
     - `schema_version === 'edufy.ast-facts.v1'`, `coverage.status === 'complete'`, `phpstan_exit === 0`, `general_errors === []`;
     - `wire_handlers` содержит `ai.runs.decide` с `slots.handler` → `AiCore\Presentation\Internal\RunsHandlers::decide` (`wrapped_in: ['DB::transaction']`), `authorizer` → `authorizeDecide`, `revalidator` → `revalidateDecide`;
     - `container_bindings` содержит и `unavailable_only`, и `conditional_live_or_unavailable` (вкл. `ConsentService`, `SchoolMembershipReader`);
     - `table_accesses` содержит `ai_tasks` (`AiCore\Domain\Models\AiTask`), `call_edges` и `capability_uses` непусты;
     - **0** путей, содержащих `/vendor/edufy/` или начинающихся с `/`.
   - Повторный запуск в `ai-run2.json`: `hash_file('sha256', 'ai-run1.json') === hash_file('sha256', 'ai-run2.json')` (побайтовый детерминизм!).
   - Запуск `tools/bin/isolation student --emit-ast-facts=storage/hybrid/modernization/T14/student.json`: проверяет наличие `apps/student/app/Workspace/AssistedProcessController.php` в собранных фактах!
   - Запуск `tools/bin/isolation admin --emit-ast-facts=storage/hybrid/modernization/T14/admin.json`: проверяет `coverage.status === 'complete'`, `scanned_php_files === 0`.
   - Проверка `astFactsFreshness()` (< 15 ms, `fresh === true` на неизменённом дереве).
   - **Негативный fail-closed тест:** на синтетической ошибке PHPStan (`general_errors` / exit != 0) `finalizeAstFacts()` маркирует `coverage.status === 'partial'` и отказывается публиковать `"complete"` без `--allow-partial`.

### Шаг 6. Зафиксировать `canonical_metadata_deltas` для `T17`
В `plan/core-ench/evidence/T14.json` добавить `canonical_metadata_deltas`:
- `target_barrier: "T17"`, `kind: "ast_facts_initial_generation"`, `reason: "Added 5 PHPStan 2.3 Collectors and ExportAstFactsRule; barrier T17 runs full 14-service ast-facts verification pass"`, `commands: ["php tools/tests/ast-facts.php", "php tools/tests/isolation-gate.php"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без регрессий:**
  - `tools/tests/isolation-gate.php`: `other_errors === 0` для анализируемых сервисов, `phpstan === null` для `admin` BFF без `app_providers`.
- **Намеренно обновляется:**
  - `tools/tests/isolation-gate.php`: дополняется проверкой генерации и схемы `ast-facts` при прогоне `isolation`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T14

composer -d tools dump-autoload \
  2>&1 | tee storage/hybrid/modernization/T14/composer-dump-autoload.log

php tools/tests/ast-facts.php \
  2>&1 | tee storage/hybrid/modernization/T14/ast-facts.log

php tools/tests/isolation-gate.php \
  2>&1 | tee storage/hybrid/modernization/T14/isolation-gate.log

php tools/bin/plan-check --verify-diff T14 \
  2>&1 | tee storage/hybrid/modernization/T14/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T14 \
  2>&1 | tee storage/hybrid/modernization/T14/plan-check-evidence.log
```

**Ожидаемые результаты:**
- `ast-facts.log`: `exit 0`; `ai.runs.decide` разрешён, `Unavailable` и `conditional_live_or_unavailable` классифицированы, `AssistedProcessController.php` покрыт, 2 прогона `ai` побайтово идентичны, fail-closed тест на ошибке PHPStan пройден.
- `isolation-gate.log`: `exit 0`.
- `plan-check --verify-diff T14` и `--verify-evidence T14`: `exit 0` (`tools/composer.lock` не изменён, в `architecture/generated/` ничего не создано).

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - `ExportAstFactsRule` всегда возвращает `[]` (0 PHPStan-ошибок), поэтому не влияет на вердикт `tools/bin/isolation` и существующие CI-гейты.
  - Существующие инструменты `tools/bin/capabilities`, `context-pack` и `impact` не модифицируются в `T14` и продолжают работать в прежнем режиме до `T24`/`T32`.
- **Безопасный откат:**
  - Откат 3 изменённых и 9 созданных файлов + `composer -d tools dump-autoload` полностью возвращает `tools/bin/isolation` в исходное состояние без влияния на runtime-приложения.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T14.json`:

- [ ] Ни один из 5 Collectors не выполняет дисковой записи; запись staging JSON происходит исключительно в `ExportAstFactsRule` (main process, `CollectedDataNode`).
- [ ] `ai.runs.decide` в `ast-facts` для `ai` разрешает захваченную переменную `$runs->decide($request)` внутри `DB::transaction(...)` в `AiCore\Presentation\Internal\RunsHandlers::decide` с `wrapped_in: ["DB::transaction"]`.
- [ ] `ContainerPortBindingCollector` корректно различает `unavailable_only` и `conditional_live_or_unavailable` в `AiCoreServiceProvider::registerUnavailableAdapters()`.
- [ ] `apps/student/app/Workspace/AssistedProcessController.php` включён в анализ сервиса `student` и присутствует в его `ast-facts`.
- [ ] В итоговых `ast-facts` JSON полностью отсутствуют пути `/vendor/edufy/` и абсолютные пути хоста (`/home/...`).
- [ ] При искусственной ошибке PHPStan (`general_errors` или exit != 0) `coverage.status` выставляется в `"partial"` и публикация как `"complete"` отклоняется fail-closed.
- [ ] Два последовательных прогона на одном commit дают побайтово идентичный JSON (0 timestamps, все массивы детерминированно отсортированы).
- [ ] `tools/composer.lock` не изменён; `tools/tests/isolation-gate.php` и `plan-check --verify-diff T14` возвращают `exit 0`.
