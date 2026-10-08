<?php

declare(strict_types=1);

// Generic tenancy + actual Platform audit model, in-memory only.
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$manifest = json_decode(file_get_contents($root.'/architecture/manifests/kernel.json'), true, flags: JSON_THROW_ON_ERROR);
$map = [];
foreach ($manifest['files'] as $entry) {
    $map[$entry['class']] = $root.'/'.$entry['source']['path'];
}
spl_autoload_register(static function (string $class) use ($map): void {
    if (isset($map[$class])) {
        require_once $map[$class];
    }
}, true, true);
$app = new Illuminate\Container\Container;
Illuminate\Container\Container::setInstance($app);
$tenant = new Platform\Infrastructure\Tenancy\TenantContextResolver;
$app->instance(Platform\Contracts\TenantContext::class, $tenant);
$school = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$other = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
$checks = 0;
$check = static function (bool $condition, string $name) use (&$checks): void {
    $checks++;
    if (! $condition) {
        throw new LogicException('FAIL: '.$name);
    }
};
$reject = static function (callable $action, string $message) use ($check): void {
    try {
        $action();
        throw new LogicException('Expected rejection.');
    } catch (LogicException $exception) {
        $check($exception->getMessage() === $message, 'exact rejection: '.$message);
    }
};
$effects = 0;
$connection = new Illuminate\Database\Connection(static function () use (&$effects): never {
    $effects++;
    throw new LogicException('Database resolution forbidden.');
});
$connection->setQueryGrammar(new class($connection) extends Illuminate\Database\Query\Grammars\PostgresGrammar {
    // Laravel 13 pretend logging interpolates through PDO escaping. Keep the
    // compiled SQL + bindings separate; this probe never needs a driver.
    public function substituteBindingsIntoRawSql($sql, $bindings) { return $sql; }
});
$resolver = new Illuminate\Database\ConnectionResolver(['probe' => $connection]);
$resolver->setDefaultConnection('probe');
Illuminate\Database\Eloquent\Model::setConnectionResolver($resolver);
$query = static fn () => new Illuminate\Database\Query\Builder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
$file = new Files\Domain\Models\File;
$file->setDateFormat('Y-m-d H:i:s');
$builder = static fn () => $file->newEloquentBuilder($query())->setModel($file);
$check($builder() instanceof Platform\Domain\Models\SchoolQueryBuilder, 'real Files model retains generic tenant builder');
$check((new ReflectionClass(Platform\Domain\Models\BelongsToSchool::class))->getFileName() === $root.'/packages/kernel/src/Platform/Domain/Models/BelongsToSchool.php', 'one physical trait implementation');
$tenant->runForSchool($school, function () use ($tenant, $other, $school, $builder, $connection, $reject, $check): void {
    $reject(fn () => $builder()->update(['school_id' => $other]), 'Доступ к другой школе запрещён.');
    $reject(fn () => $builder()->insert(['school_id' => $other]), 'Доступ к другой школе запрещён.');
    $reject(fn () => $builder()->insert(['original_name' => 'missing-school']), 'Школьный INSERT требует явный school_id.');
    $reject(fn () => $builder()->insert(['school_id' => 17]), 'school_id должен быть uuid-строкой или null.');
    $reject(fn () => $builder()->upsert([['school_id' => $school]], ['id']), 'Школьный upsert требует repository с tenant-предикатом.');
    foreach (['insertUsing', 'insertOrIgnoreUsing', 'updateOrInsert'] as $method) {
        $reject(fn () => $builder()->$method([]), 'Массовая запись школьных строк требует repository с tenant-предикатом.');
    }
    $logs = $connection->pretend(fn () => $builder()->where('id', 'file')->update(['original_name' => 'new-name']));
    $check(count($logs) === 1 && str_contains($logs[0]['query'], '"att_files"."school_id" = ?'), 'normal update retains tenant predicate');
    $check(in_array($school, $logs[0]['bindings'], true), 'normal update binds selected school');
    $logs = $connection->pretend(fn () => $builder()->where('id', 'file')->delete());
    $check(count($logs) === 1 && str_contains($logs[0]['query'], '"att_files"."school_id" = ?'), 'normal delete retains tenant predicate');
    $check(in_array($school, $logs[0]['bindings'], true), 'normal delete binds selected school');
    $logs = $connection->pretend(fn () => $builder()->insert(['school_id' => $school, 'id' => 'file']));
    $check(count($logs) === 1 && in_array($school, $logs[0]['bindings'], true), 'valid insert stays allowed with explicit school');
});
$scoped = $builder();
$tenant->runForSchool($school, fn () => (new Platform\Infrastructure\Tenancy\BelongsToSchoolScope)->apply($scoped, $file));
$check(in_array($school, $scoped->getQuery()->getBindings(), true), 'scope applies current tenant binding');
$tenant->runForSchool($other, fn () => $reject(fn () => $scoped->getQuery()->applyBeforeQueryCallbacks(), 'Доступ к другой школе запрещён.'));
$audit = new Platform\Domain\Models\AuditLog;
$auditBuilder = $audit->newEloquentBuilder($query())->setModel($audit);
$check($auditBuilder instanceof Platform\Domain\Models\AuditQueryBuilder, 'actual AuditLog selects owner-specific builder');
$reject(fn () => $auditBuilder->update(['action' => 'edit']), 'AuditLog — append-only.');
$reject(fn () => $auditBuilder->delete(), 'AuditLog — append-only.');
$reject(fn () => $auditBuilder->find(1), 'AuditLog адресуется полным AuditKey, find(id) запрещён.');
$check($effects === 0, 'all behavior verified before PDO resolution');
$check(! str_contains(file_get_contents($root.'/packages/kernel/src/Platform/Domain/Models/SchoolQueryBuilder.php'), 'AuditLog'), 'generic builder contains no audit business reference');
echo json_encode(['status' => 'PASS', 'php' => PHP_VERSION, 'assertions' => $checks,
    'resources' => 'in_memory_query_compilation_and_pretend_only_no_database', 'database_resolution_effects' => $effects,
    'kernel_trio' => ['Platform\\Domain\\Models\\BelongsToSchool', 'Platform\\Domain\\Models\\SchoolQueryBuilder', 'Platform\\Infrastructure\\Tenancy\\BelongsToSchoolScope'],
    'audit_builder' => $auditBuilder::class], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
