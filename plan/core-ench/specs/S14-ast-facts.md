# S14: Производство PHPStan 2.3 AST Facts (`architecture/generated/ast-facts/<service>.json`)

> **Применяется к задачам:** `T14` (основная), `T17` (барьерная генерация), `T24` / `T32` (потребители)
> **Реальные исходники (`6503d7ba6`):**
> - `tools/bin/isolation:75-186`
> - `tools/composer.json:1-26` (`phpstan/phpstan: 2.3.1`, `larastan/larastan: v3.13.0`)
> - `modules/ai/AiCore/src/AiCoreServiceProvider.php:451-525` (`ai.runs.decide` с замыканием `$runs` и `registerUnavailableAdapters`)
> - `apps/student/app/Workspace/AssistedProcessController.php:1-327` (BFF-код в `apps/student/app/`, пропускаемый сейчас на `tools/bin/isolation:97`)
> - `tools/tests/isolation-gate.php:1-73`

## 1. Архитектура: 5 PHPStan 2.3 Collectors + Main-Process `ExportAstFactsRule`

### 1.1. Почему нельзя писать общий JSON из worker-процессов PHPStan
PHPStan 2.3 выполняет анализ файлов в параллельном пуле worker-процессов (кроме fallback `maximumNumberOfProcesses: 1`). Если Collector напрямую открывает и дописывает `ast-facts/<service>.json`, возникают:
- гонки записи (повреждённый JSON, потеря записей от других воркеров);
- недетерминированный порядок записей (нарушение воспроизводимости diff);
- потеря частичных данных при падении одного воркера.

**Обязательный паттерн PHPStan 2.3 (`CollectedDataNode`):**
1. Пять классов `Collector` (зарегистрированы тегом `phpstan.collector`) **не выполняют никакой дисковой записи** — они возвращают только сериализуемые массивы (JSON-совместимые скаляры и списки), привязанные к имени файла.
2. Единственное правило `ExportAstFactsRule implements Rule<CollectedDataNode>` (тег `phpstan.rules.rule`) запускается PHPStan **строго один раз в главном процессе** после сборки данных от всех воркеров.
3. `ExportAstFactsRule::processNode(CollectedDataNode $node, Scope $scope)` забирает результаты всех 5 коллекторов через `$node->get(<Collector>::class)`, нормализует пути (срезает зеркало `apps/<service>/vendor/edufy/<pkg>/`), детерминированно сортирует все массивы и атомарно записывает результат во временный staging-файл (передаваемый через параметр `%edufyAstFactsOut%`), после чего `tools/bin/isolation` верифицирует статус PHPStan и публикует финальный JSON.

> **Критично (Fail-Closed на внутренних ошибках PHPStan):** `ExportAstFactsRule` пишет staging-артефакт, но финальный статус `coverage.status` выставляет orchestrator (`tools/bin/lib/ast-facts.php`, вызываемый из `tools/bin/isolation`). Если PHPStan завершился с `general_errors !== []`, крэшем без успешного serial-retry, `unknown_class_refs > 0` или ненулевым exit-кодом — артефакт **НИКОГДА не публикуется как `complete`**. Он либо маркируется `"coverage": { "status": "partial", "gaps": [...] }`, либо (в режиме `--strict-facts` / барьерной генерации) прерывает публикацию с exit `1`.

### 1.2. Autoload для `tools/phpstan/` в `tools/composer.json`

В `tools/composer.json` добавляется PSR-4 секция, чтобы классы коллекторов и правил загружались без ручных `require`:

```json
{
    "autoload": {
        "psr-4": {
            "EdufyTools\\PhpStan\\": "phpstan/"
        }
    }
}
```

Все 6 PHP-классов размещаются строго по `write_scope` задачи `T14`:
- `tools/phpstan/Collectors/WireHandlerBindingCollector.php`
- `tools/phpstan/Collectors/ContainerPortBindingCollector.php`
- `tools/phpstan/Collectors/EloquentTableAccessCollector.php`
- `tools/phpstan/Collectors/CallEdgeCollector.php`
- `tools/phpstan/Collectors/CapabilityUseCollector.php`
- `tools/phpstan/Rules/ExportAstFactsRule.php`
- `tools/phpstan/ast-facts.neon`
- `tools/bin/lib/ast-facts.php`

### 1.3. Конфигурация `tools/phpstan/ast-facts.neon`

```neon
parametersSchema:
    edufyAstFacts: structure([
        service: string()
        outputPath: string()
        repoRoot: string()
        vendorMirrorMap: arrayOf(string(), string())
    ])

parameters:
    edufyAstFacts:
        service: ''
        outputPath: ''
        repoRoot: ''
        vendorMirrorMap: []

services:
    -
        class: EdufyTools\PhpStan\Collectors\WireHandlerBindingCollector
        tags: [phpstan.collector]
    -
        class: EdufyTools\PhpStan\Collectors\ContainerPortBindingCollector
        tags: [phpstan.collector]
    -
        class: EdufyTools\PhpStan\Collectors\EloquentTableAccessCollector
        tags: [phpstan.collector]
    -
        class: EdufyTools\PhpStan\Collectors\CallEdgeCollector
        tags: [phpstan.collector]
    -
        class: EdufyTools\PhpStan\Collectors\CapabilityUseCollector
        tags: [phpstan.collector]
    -
        class: EdufyTools\PhpStan\Rules\ExportAstFactsRule
        arguments:
            service: %edufyAstFacts.service%
            outputPath: %edufyAstFacts.outputPath%
            repoRoot: %edufyAstFacts.repoRoot%
            vendorMirrorMap: %edufyAstFacts.vendorMirrorMap%
        tags: [phpstan.rules.rule]
```

> `ExportAstFactsRule::processNode()` всегда возвращает `[]` (0 PHPStan-ошибок), чтобы не ломать существующий `tools/tests/isolation-gate.php` (`other_errors === 0`). Ошибки записи staging-файла выбрасывают `RuntimeException`, переводя запуск в `general_errors` (fail-closed).

## 2. Покрытие BFF-кода (`apps/student/app/` и `apps/<service>/src/`)

В текущем `tools/bin/isolation:96-99` анализируется только `$app.'/src'`:
```php
if (($service['app_providers'] ?? []) !== [] && is_dir($app.'/src')) {
    $paths[] = $app.'/src';
}
```
Из-за этого `apps/student/app/Workspace/AssistedProcessController.php` (327 строк продовой логики Student BFF) полностью невидим для PHPStan и `ast-facts`.

**Обязательное исправление в `tools/bin/isolation`:**
1. Для каждого сервиса с `app_providers !== []` или `kind === 'bff'` собирать пути из:
   - всех PSR-4 директорий `apps/<service>/composer.json` `autoload.psr-4` (например `apps/student/src`);
   - `$app.'/app'` — если директория существует и содержит `.php` файлы (решает `apps/student/app/Workspace/AssistedProcessController.php`!).
2. Добавить в `bootstrap.php` shim учёт `apps/student/app/` (не исключать `App\\` классы из `scanDirectories`, а включать `$app.'/app'` и в `scanDirectories`, и в `paths`).
3. Для `admin` BFF (где `modules === []`, `app_providers === []` и нет PHP-файлов в `src/`/`app/`) `tools/bin/isolation` генерирует валидный минимальный `ast-facts/admin.json` с `coverage.status = "complete"`, `scanned_php_files = 0`, пустыми массивами фактов и явной пометкой `kind = "bff_empty"`, не ломая `tools/tests/isolation-gate.php:41-44` (где `phpstan === null` для сервиса без модулей и `app_providers`).

## 3. Детальная реализация 5 PHPStan 2.3 Collectors

### 3.1. `WireHandlerBindingCollector` (решение задачи `$runs->decide($request)` в `ai.runs.decide`)

В `modules/ai/AiCore/src/AiCoreServiceProvider.php:454-471`:
```php
$runs = $this->app->make(Presentation\Internal\RunsHandlers::class);
$requests = $this->app->make(Presentation\Internal\RunRequestsHandlers::class);
$handlers->bind('ai.runs.decide',
    fn ($request) => DB::transaction(fn () => $runs->decide($request)),
    fn ($request) => $runs->authorizeDecide($request),
    revalidate: fn ($request) => $runs->revalidateDecide($request),
);
```

Regex-парсеры (`tools/bin/capabilities:190` и `contextHandlers()`) не способны отследить захваченную переменную `$runs` внутри вложенного замыкания `DB::transaction(fn () => $runs->decide($request))`.

`WireHandlerBindingCollector` вешается на `PhpParser\Node\Expr\MethodCall`:
1. Проверяет, что имя метода `bind`, а тип receiver (`$scope->getType($node->var)`) является `Edufy\Wire\Server\HandlerRegistry` (либо в случае недоступного типа — имя переменной `$handlers` и первый аргумент строковый литерал формата `/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/`).
2. Извлекает `operation_id` из первого аргумента через `$scope->getType($arg0)->getConstantStrings()`.
3. Для каждого callback-аргумента (`handler` — позиционный 1, `authorizer` — 2 / `authorize`, `preparer` — 3 / `prepare`, `revalidator` — 4 / `revalidate`, `observeReplay` — 5 / `observeReplay`) запускает рекурсивный обход AST callback-узла (`ArrowFunction`, `Closure`, `FirstClassCallable`, `array [$obj, 'method']`), проваливаясь внутрь обёрток транзакций/контекста (`DB::transaction`, `TenantContext::runFor`, `TenantSqlTransaction::run`) и разрешая тип receiver через `$scope->getType($call->var)`:

```php
<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Edufy\Wire\Server\HandlerRegistry;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\ObjectType;

/**
 * @implements Collector<MethodCall, array<string, mixed>>
 */
final class WireHandlerBindingCollector implements Collector
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (! $node->name instanceof Identifier || $node->name->toString() !== 'bind') {
            return null;
        }

        $receiverType = $scope->getType($node->var);
        if (! (new ObjectType(HandlerRegistry::class))->isSuperTypeOf($receiverType)->yes()) {
            return null;
        }

        $args = $node->getArgs();
        if (! isset($args[0])) {
            return null;
        }

        $strings = $scope->getType($args[0]->value)->getConstantStrings();
        if (count($strings) !== 1) {
            return [
                'operation_id' => null,
                'line' => $node->getStartLine(),
                'resolution' => 'dynamic_operation_id',
                'gap' => 'non-literal operation_id in HandlerRegistry::bind()',
            ];
        }

        $operationId = $strings[0]->getValue();
        $slots = $this->mapBindSlots($args);
        $resolvedSlots = [];
        $gaps = [];

        foreach ($slots as $slotName => $expr) {
            $targets = $this->resolveCallbackTargets($expr, $scope);
            $resolvedSlots[$slotName] = $targets['targets'];
            foreach ($targets['gaps'] as $gap) {
                $gaps[] = "{$operationId}.{$slotName}: {$gap}";
            }
        }

        return [
            'operation_id' => $operationId,
            'line' => $node->getStartLine(),
            'resolution' => $gaps === [] ? 'resolved' : 'partial',
            'slots' => $resolvedSlots,
            'gaps' => $gaps,
        ];
    }

    /**
     * @param  list<Arg>  $args
     * @return array<string, Expr>
     */
    private function mapBindSlots(array $args): array
    {
        $positionalMap = [
            1 => 'handler',
            2 => 'authorizer',
            3 => 'preparer',
            4 => 'revalidator',
            5 => 'observe_replay',
        ];
        $namedMap = [
            'handler' => 'handler',
            'authorizer' => 'authorizer',
            'authorize' => 'authorizer',
            'preparer' => 'preparer',
            'prepare' => 'preparer',
            'revalidator' => 'revalidator',
            'revalidate' => 'revalidator',
            'observeReplay' => 'observe_replay',
        ];

        $out = [];
        foreach ($args as $index => $arg) {
            if ($index === 0) {
                continue;
            }
            $slot = $arg->name !== null
                ? ($namedMap[$arg->name->toString()] ?? $arg->name->toString())
                : ($positionalMap[$index] ?? "arg_{$index}");
            $out[$slot] = $arg->value;
        }

        return $out;
    }

    /**
     * Разрешает вызовы внутри замыкания, включая захваченные переменные ($runs->decide($request))
     * и транзакционные обёртки (DB::transaction(fn () => $runs->decide($request))).
     *
     * @return array{targets: list<array{class: string, method: string, wrapped_in: list<string>}>, gaps: list<string>}
     */
    private function resolveCallbackTargets(Expr $expr, Scope $scope): array
    {
        $finder = new NodeFinder();
        $targets = [];
        $gaps = [];
        $wrappers = [];

        $staticCalls = $finder->findInstanceOf($expr, StaticCall::class);
        foreach ($staticCalls as $sc) {
            if ($sc->name instanceof Identifier && $sc->name->toString() === 'transaction') {
                $wrappers[] = 'DB::transaction';
            }
        }

        /** @var list<MethodCall> $methodCalls */
        $methodCalls = $finder->findInstanceOf($expr, MethodCall::class);
        foreach ($methodCalls as $call) {
            if (! $call->name instanceof Identifier) {
                $gaps[] = 'dynamic method name in wire handler closure';
                continue;
            }
            $method = $call->name->toString();
            // Пропускаем промежуточные фабричные вызовы контейнера ($this->app->make(X::class)->read())
            if ($method === 'make' || $method === 'makeWith') {
                continue;
            }

            // 1. Прямое разрешение через Scope::getType() (работает для захваченных переменных $runs, $requests, $this->app->make(...))
            $varType = $scope->getType($call->var);
            $classes = $varType->getObjectClassNames();

            // 2. Запасной путь для inline $this->app->make(Foo::class)->bar() если вложенный sub-scope вернул mixed
            if ($classes === [] && $call->var instanceof MethodCall
                && $call->var->name instanceof Identifier
                && $call->var->name->toString() === 'make'
                && isset($call->var->getArgs()[0])) {
                $classes = array_map(
                    static fn ($cs): string => $cs->getValue(),
                    $scope->getType($call->var->getArgs()[0]->value)->getConstantStrings(),
                );
            }

            if ($classes === []) {
                $gaps[] = "unresolved receiver for ->{$method}() at line {$call->getStartLine()}";
                continue;
            }

            foreach ($classes as $fqcn) {
                $targets[] = [
                    'class' => ltrim($fqcn, '\\'),
                    'method' => $method,
                    'wrapped_in' => array_values(array_unique($wrappers)),
                ];
            }
        }

        // Если внутри замыкания нет MethodCall, но есть StaticCall (не DB::transaction)
        if ($targets === []) {
            foreach ($staticCalls as $sc) {
                if (! $sc->name instanceof Identifier || $sc->name->toString() === 'transaction') {
                    continue;
                }
                if ($sc->class instanceof Node\Name) {
                    $targets[] = [
                        'class' => ltrim($scope->resolveName($sc->class), '\\'),
                        'method' => $sc->name->toString(),
                        'wrapped_in' => array_values(array_unique($wrappers)),
                    ];
                }
            }
        }

        if ($targets === [] && $gaps === []) {
            $gaps[] = 'no resolvable call target inside wire callback';
        }

        return ['targets' => $targets, 'gaps' => $gaps];
    }
}
```

> **Ключевая проверка для `ai.runs.decide`:** на реальном `AiCoreServiceProvider.php:454,467-471` PHPStan + Larastan выводит тип переменной `$runs` (из `$this->app->make(Presentation\Internal\RunsHandlers::class)`) как `AiCore\Presentation\Internal\RunsHandlers` в scope метода `registerWire()`. Когда `WireHandlerBindingCollector` обрабатывает узел `$handlers->bind('ai.runs.decide', ...)`, `$scope` — это scope выражения `MethodCall` в `registerWire()`, где `$runs` **уже определена с точным `ObjectType`**, поэтому `$scope->getType($call->var)` возвращает `AiCore\Presentation\Internal\RunsHandlers`! Результат для `ai.runs.decide`:
> - `slots.handler` → `AiCore\Presentation\Internal\RunsHandlers::decide` (`wrapped_in: ["DB::transaction"]`)
> - `slots.authorizer` → `AiCore\Presentation\Internal\RunsHandlers::authorizeDecide`
> - `slots.revalidator` → `AiCore\Presentation\Internal\RunsHandlers::revalidateDecide`

### 3.2. `ContainerPortBindingCollector` (обнаружение `*\Unavailable\*` и условных live/unavailable привязок)

Вешается на `MethodCall` для методов контейнера `bind`, `bindIf`, `singleton`, `singletonIf`, `scoped`, `scopedIf` (receiver: `Illuminate\Contracts\Container\Container` / `Illuminate\Foundation\Application`):
1. Извлекает `abstract` (FQCN интерфейса/порта) из 1-го аргумента через `$scope->getType($args[0]->value)->getConstantStrings()`.
2. Анализирует 2-й аргумент (`concrete`):
   - **Class-string literal** (`PolicySnapshotSettings::class`, `UnavailableEventBus::class`): один concrete-класс, `conditional: false`.
   - **Closure / ArrowFunction** (как в `AiCoreServiceProvider.php:488-518`): обходит все узлы `Node\Stmt\Return_` / тело `ArrowFunction`, собирая типы возвращаемых выражений (`$scope->getType($ret->expr)->getObjectClassNames()`, а также все `Node\Expr\New_` внутри return/ternary веток, например `$client === null ? new SchoolSchoolMembershipReader : new HttpSchoolMembershipReader(...)`).
3. Классифицирует каждый concrete-класс:
   - `unavailable`: FQCN содержит `\Unavailable\` или класс реализует маркер / бросает `CapabilityUnavailable`;
   - `live`: все прочие реализации (`Http*`, `Eloquent*`, `Local*`, `PolicySnapshot*`).
4. Определяет `binding_kind`:
   - `unavailable_only` — только unavailable-реализации;
   - `conditional_live_or_unavailable` — есть и live, и unavailable ветка (как `ConsentService`, `SchoolMembershipReader`, `StudentAgeReader` в `AiCoreServiceProvider.php:488-518`);
   - `live_only` — только live-реализации;
   - `unresolved` — добавляется запись в `coverage.gaps`.

```php
<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Collectors;

use Illuminate\Contracts\Container\Container;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Type\ObjectType;

/**
 * @implements Collector<MethodCall, array<string, mixed>>
 */
final class ContainerPortBindingCollector implements Collector
{
    private const BIND_METHODS = ['bind', 'bindIf', 'singleton', 'singletonIf', 'scoped', 'scopedIf'];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (! $node->name instanceof Identifier || ! in_array($node->name->toString(), self::BIND_METHODS, true)) {
            return null;
        }
        if (! (new ObjectType(Container::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return null;
        }

        $args = $node->getArgs();
        if (! isset($args[0])) {
            return null;
        }
        $abstracts = $scope->getType($args[0]->value)->getConstantStrings();
        if (count($abstracts) !== 1) {
            return null;
        }
        $abstract = ltrim($abstracts[0]->getValue(), '\\');
        $concretes = [];

        if (! isset($args[1])) {
            $concretes[] = $abstract;
        } else {
            $concreteExpr = $args[1]->value;
            $constStrings = $scope->getType($concreteExpr)->getConstantStrings();
            if ($constStrings !== []) {
                foreach ($constStrings as $cs) {
                    $concretes[] = ltrim($cs->getValue(), '\\');
                }
            } elseif ($concreteExpr instanceof Closure || $concreteExpr instanceof ArrowFunction) {
                $finder = new NodeFinder();
                /** @var list<New_> $news */
                $news = $finder->findInstanceOf($concreteExpr, New_::class);
                foreach ($news as $newNode) {
                    if ($newNode->class instanceof Name) {
                        $concretes[] = ltrim($scope->resolveName($newNode->class), '\\');
                    }
                }
                // Дополнительно извлекаем типы возвращаемого значения closure (на случай фабричного метода)
                $closureType = $scope->getType($concreteExpr);
                foreach ($closureType->getCallableParametersAcceptors($scope) as $acceptor) {
                    foreach ($acceptor->getReturnType()->getObjectClassNames() as $retClass) {
                        if ($retClass !== $abstract) {
                            $concretes[] = ltrim($retClass, '\\');
                        }
                    }
                }
            }
        }

        $concretes = array_values(array_unique($concretes));
        sort($concretes, SORT_STRING);

        $unavailable = array_values(array_filter(
            $concretes,
            static fn (string $fqcn): bool => str_contains($fqcn, '\\Unavailable\\') || str_starts_with(basename(str_replace('\\', '/', $fqcn)), 'Unavailable'),
        ));
        $live = array_values(array_diff($concretes, $unavailable));

        $bindingKind = match (true) {
            $concretes === [] => 'unresolved',
            $unavailable !== [] && $live !== [] => 'conditional_live_or_unavailable',
            $unavailable !== [] => 'unavailable_only',
            default => 'live_only',
        };

        return [
            'method' => $node->name->toString(),
            'abstract' => $abstract,
            'concretes' => $concretes,
            'live_concretes' => $live,
            'unavailable_concretes' => $unavailable,
            'binding_kind' => $bindingKind,
            'line' => $node->getStartLine(),
            'provider_class' => $scope->getClassReflection()?->getName(),
            'provider_method' => $scope->getFunctionName(),
        ];
    }
}
```

### 3.3. `EloquentTableAccessCollector` (`$table`, `#[Table]`, `DB::table`, Raw SQL)

Собирает **два** типа узлов (через общий `Node` или разделением внутри `processNode` на `Class_`, `StaticCall`, `MethodCall`):
1. **Декларации Eloquent-моделей (`Illuminate\Database\Eloquent\Model`):**
   - PHP 8 атрибут `#[Illuminate\Database\Eloquent\Attributes\Table(name: '...')]` (или `#[Table('...')]`) на классе (Laravel 13 поддерживает атрибут `#[Table]`);
   - свойство `protected $table = '...'` (дефолтное значение свойства);
   - метод `getTable()` с константным return-типом через PHPStan reflection;
   - fallback: если модель не задаёт `$table`, фиксируется Larastan/Laravel snake-plural имя с пометкой `source: "eloquent_convention"`.
2. **Прямые SQL / Query Builder обращения:**
   - `DB::table('...')`, `$connection->table('...')`, `Schema::table('...')` → `kind: "query_builder"`;
   - `DB::select/insert/update/delete/statement(...)` со строковым SQL → извлечение имён таблиц из `FROM|JOIN|INTO|UPDATE` (с пометкой `kind: "raw_sql"`).
   - Если первый аргумент `DB::table($var)` не константная строка → фиксируется `gap` в `coverage.gaps` (никогда не замалчивается!).

```php
// Фрагмент извлечения таблицы модели (EloquentTableAccessCollector)
private function extractModelTable(Node\Stmt\Class_ $node, Scope $scope): ?array
{
    $fqcn = $node->namespacedName?->toString();
    if ($fqcn === null || ! $this->reflectionProvider->hasClass($fqcn)) {
        return null;
    }
    $reflection = $this->reflectionProvider->getClass($fqcn);
    if (! $reflection->isSubclassOf(Model::class) || $reflection->isAbstract()) {
        return null;
    }

    // 1. Атрибут #[Table('...')] (Laravel 13)
    foreach ($node->attrGroups as $group) {
        foreach ($group->attrs as $attr) {
            $attrName = ltrim($scope->resolveName($attr->name), '\\');
            if ($attrName === 'Illuminate\\Database\\Eloquent\\Attributes\\Table' && isset($attr->args[0])) {
                $strings = $scope->getType($attr->args[0]->value)->getConstantStrings();
                if (count($strings) === 1) {
                    return ['kind' => 'eloquent_model', 'source' => 'attribute', 'class' => $fqcn, 'table' => $strings[0]->getValue(), 'line' => $node->getStartLine()];
                }
            }
        }
    }

    // 2. Свойство protected $table = '...'
    foreach ($node->getProperties() as $prop) {
        foreach ($prop->props as $item) {
            if ($item->name->toString() === 'table' && $item->default !== null) {
                $strings = $scope->getType($item->default)->getConstantStrings();
                if (count($strings) === 1) {
                    return ['kind' => 'eloquent_model', 'source' => 'property', 'class' => $fqcn, 'table' => $strings[0]->getValue(), 'line' => $item->getStartLine()];
                }
            }
        }
    }

    return ['kind' => 'eloquent_model', 'source' => 'unresolved_property', 'class' => $fqcn, 'table' => null, 'line' => $node->getStartLine(), 'gap' => "Model {$fqcn} has no literal \$table or #[Table]"];
}
```

### 3.4. `CallEdgeCollector` (статический граф вызовов + FSM-переходы + `DB::transaction` границы)

Вешается на `Node\Expr\CallLike` (`MethodCall`, `StaticCall`, `New_`) внутри методов классов (пропуская тесты и `vendor/`):
- Записывает ребро `{ "from": "Class::method", "to": "TargetClass::method", "kind": "method|static|new|fsm_fire|tx_boundary", "line": N }`.
- Для receiver `$call->var` использует `$scope->getType($call->var)->getObjectClassNames()` (включая свойства из конструктора, локальные переменные, возвращаемые типы методов, захваченные переменные замыканий!).
- Специально распознаёт:
  1. `DB::transaction(...)` / `->transaction(...)` → помечает `from` флагом `commit_boundary: true` (используется `ctx slice` на уровне L2).
  2. `->fire(edge: '<name>', ...)` и `new NamedTransition(name: '<name>', ...)` / `new NamedCreationTransition(name: '<name>', ...)` → связывает `from` с FSM-переходом `<name>` и вызовами внутри его замыканий (`guard`/`policy`/`action`), устраняя хрупкий regex из `tools/bin/capabilities:169,253`.
  3. Вызовы через `OwnerAdmission::resolve(..., T::class)->m(...)` и `app(T::class)->m(...)` → разрешает `T` через `getConstantStrings()`.

### 3.5. `CapabilityUseCollector` (требуемые capabilities и `CapabilityUnavailable` адаптеры)

Вешается на `StaticCall` и `New_`:
- `OwnerAdmission::require('<id>')` и `ServiceCatalog::requireCapability('<id>')` → `kind: "owner_require"`, `capability_id`, `caller: "Class::method"`, `line`.
- `throw new CapabilityUnavailable('<id>', ...)` / `CapabilityUnavailable::for('<id>', ...)` (включая `Infrastructure/Unavailable/*`) → `kind: "unavailable_throw"`, `capability_id`, `caller: "Class::method"`, `line`.
- Если `<id>` передаётся не строковым литералом → фиксируется в `coverage.gaps`.

## 4. Нормализация путей, Fingerprints и JSON Schema `architecture/generated/ast-facts/<service>.json`

### 4.1. Нормализация путей (запрет vendor-зеркал в артефактах)
`tools/bin/isolation` анализирует зеркальные копии модулей в `apps/<service>/vendor/edufy/<pkg>/src/...`.
В `architecture/generated/ast-facts/<service>.json` **НИКОГДА** не должны попадать пути `apps/<service>/vendor/edufy/...` или абсолютные пути `/home/...`!
`ExportAstFactsRule` получает `vendorMirrorMap`:
```php
[
    "{$root}/apps/ai/vendor/edufy/ai-core/" => 'modules/ai/AiCore/',
    "{$root}/apps/student/src/" => 'apps/student/src/',
    "{$root}/apps/student/app/" => 'apps/student/app/',
]
```
Любой путь нормализуется к workspace-relative (`modules/<service>/<Module>/...` или `apps/<service>/...`). Если после нормализации путь всё ещё начинается с `/` или содержит `/vendor/edufy/`, `ExportAstFactsRule` выбрасывает исключение (fail-closed).

### 4.2. Fingerprints (обнаружение устаревания без бута PHPStan)
В `tools/bin/lib/ast-facts.php` реализуется детерминированный расчёт `fingerprints` (используемый потом в `T24` `ctx` / `capabilities --enable` и `T32` `impact`):
- `sources_sha256`: SHA-256 от отсортированного списка `"<rel_path>\0<file_sha256>\n"` всех анализируемых `.php` файлов сервиса (`modules/<service>/*/src`, extra PSR-4 autoload dirs, `apps/<service>/src`, `apps/<service>/app`).
- `config_sha256`: SHA-256 от `apps/<service>/service.json`, `tools/phpstan/ast-facts.neon` и всех `modules/<service>/*/composer.json`.
- `vendor_sha256`: SHA-256 от `apps/<service>/composer.lock` и `tools/composer.lock`.

`astFactsFreshness(string $root, string $service): array` сверяет текущие `sources_sha256`, `config_sha256`, `vendor_sha256` с полями в `architecture/generated/ast-facts/<service>.json` за `< 15 ms` без запуска PHPStan или Laravel!

### 4.3. JSON Schema и конкретный пример `architecture/generated/ast-facts/ai.json`

```json
{
  "schema_version": "edufy.ast-facts.v1",
  "service": "ai",
  "kind": "owner",
  "modules": [
    "AiCore"
  ],
  "analyzer": {
    "tool": "phpstan",
    "phpstan_version": "2.3.1",
    "larastan_version": "3.13.0",
    "level": 0,
    "retry": null
  },
  "fingerprints": {
    "sources_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
    "config_sha256": "8f434346648f6b96df89dda901c5176b10a6d83961dd3c1ac88b59b2dc327aa4",
    "vendor_sha256": "2c26b46b68ffc68ff99b453c1d30413413422d706483bfa0f98a5e886266e7ae"
  },
  "coverage": {
    "status": "complete",
    "scanned_php_files": 241,
    "phpstan_exit": 0,
    "general_errors": [],
    "gaps": []
  },
  "wire_handlers": [
    {
      "operation_id": "ai.runs.decide",
      "file": "modules/ai/AiCore/src/AiCoreServiceProvider.php",
      "line": 467,
      "resolution": "resolved",
      "slots": {
        "handler": [
          {
            "class": "AiCore\\Presentation\\Internal\\RunsHandlers",
            "method": "decide",
            "wrapped_in": [
              "DB::transaction"
            ]
          }
        ],
        "authorizer": [
          {
            "class": "AiCore\\Presentation\\Internal\\RunsHandlers",
            "method": "authorizeDecide",
            "wrapped_in": []
          }
        ],
        "revalidator": [
          {
            "class": "AiCore\\Presentation\\Internal\\RunsHandlers",
            "method": "revalidateDecide",
            "wrapped_in": []
          }
        ]
      }
    }
  ],
  "container_bindings": [
    {
      "abstract": "AiCore\\Application\\Ports\\Identity\\ConsentService",
      "binding_kind": "conditional_live_or_unavailable",
      "concretes": [
        "AiCore\\Infrastructure\\Clients\\Identity\\HttpConsentService",
        "AiCore\\Infrastructure\\Unavailable\\IdentityConsentService"
      ],
      "live_concretes": [
        "AiCore\\Infrastructure\\Clients\\Identity\\HttpConsentService"
      ],
      "unavailable_concretes": [
        "AiCore\\Infrastructure\\Unavailable\\IdentityConsentService"
      ],
      "method": "bind",
      "provider_class": "AiCore\\AiCoreServiceProvider",
      "provider_method": "registerUnavailableAdapters",
      "file": "modules/ai/AiCore/src/AiCoreServiceProvider.php",
      "line": 488
    }
  ],
  "table_accesses": [
    {
      "kind": "eloquent_model",
      "source": "property",
      "table": "ai_tasks",
      "symbol": "AiCore\\Domain\\Models\\AiTask",
      "file": "modules/ai/AiCore/src/Domain/Models/AiTask.php",
      "line": 22
    }
  ],
  "call_edges": [
    {
      "from": "AiCore\\Presentation\\Internal\\RunsHandlers::decide",
      "to": "AiCore\\Application\\Run\\ConfirmAgentRun::execute",
      "kind": "method",
      "commit_boundary": false,
      "file": "modules/ai/AiCore/src/Presentation/Internal/RunsHandlers.php",
      "line": 104
    }
  ],
  "capability_uses": [
    {
      "capability_id": "ai.application.run.ConfirmAgentRun.execute",
      "kind": "owner_require",
      "caller": "AiCore\\Application\\Run\\ConfirmAgentRun::execute",
      "file": "modules/ai/AiCore/src/Application/Run/ConfirmAgentRun.php",
      "line": 31
    }
  ]
}
```

## 5. CLI-интерфейс `tools/bin/isolation` и политика публикации

`tools/bin/isolation <service>` получает опциональный флаг `--emit-ast-facts[=<path>]` (по умолчанию в обычном запуске `isolation` пишет факты в `<out>/<service>.ast-facts.json`, а при передаче `--emit-ast-facts=architecture/generated/ast-facts/<service>.json` — обновляет канонический файл **только** если `coverage.status === "complete"` или явно указан `--allow-partial`).
- Детерминизм проверяется повторным запуском: два последовательных прогона на одном commit дают побайтово идентичный JSON (`sha256` совпадает — нет timestamp, PID или абсолютных путей).
- В `T14` **НЕ** коммитятся `GEN`-артефакты, если `architecture/generated/ast-facts/*.json` генерируется на барьере `T17`; `tools/tests/ast-facts.php` проверяет все 5 коллекторов, нормализацию путей, `ai.runs.decide`, `Unavailable\*` привязки, `apps/student/app/Workspace/AssistedProcessController.php` и отказ публикации `complete` при PHPStan-ошибке на изолированных временных директориях (`storage/hybrid/modernization/T14/`).

## 6. Чеклист ловушек ревьюера
- [ ] Ни один Collector не пишет файлы на диск; запись выполняется **только** в `ExportAstFactsRule` (main process, `CollectedDataNode`).
- [ ] `ai.runs.decide` в `ast-facts/ai.json` разрешает `$runs->decide($request)` внутри `DB::transaction(...)` в `AiCore\Presentation\Internal\RunsHandlers::decide` с `wrapped_in: ["DB::transaction"]`.
- [ ] `ContainerPortBindingCollector` обнаруживает оба варианта в `AiCoreServiceProvider::registerUnavailableAdapters()`: и `unavailable_only`, и `conditional_live_or_unavailable` (как `ConsentService`, `SchoolMembershipReader`).
- [ ] `apps/student/app/Workspace/AssistedProcessController.php` входит в `paths` и `scanDirectories` сервиса `student` и присутствует в `ast-facts/student.json`.
- [ ] В `ast-facts/<service>.json` нет ни одного пути `/vendor/edufy/` и ни одного абсолютного пути хоста (`/home/...`).
- [ ] При искусственной ошибке PHPStan (`general_errors` или exit != 0) `coverage.status` становится `"partial"`, а публикация как `"complete"` отклоняется.
- [ ] Повторный прогон `tools/bin/isolation` на неизменённых исходниках даёт побайтово идентичный JSON (0 timestamps, все массивы отсортированы).
- [ ] Существующий `tools/tests/isolation-gate.php` остаётся зелёным (`other_errors === 0`, `admin` без `app_providers` по-прежнему корректен).
