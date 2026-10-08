<?php

declare(strict_types=1);

// Review experiment only. No product autoloader, owner boot, SQL, or owner methods.
$root = dirname(__DIR__, 5);
require $root.'/packages/kernel/src/Platform/Contracts/TenantSqlOwnerExemption.php';
require $root.'/packages/kernel/src/Platform/Contracts/TenantSqlOwnerExemptions.php';
require $root.'/packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php';
require $root.'/app/Runtime/RegistrationScope.php';

final class ReviewExemption implements \Platform\Contracts\TenantSqlOwnerExemption
{
    public function bypassesStatement(string $sql): bool { throw new LogicException('Method forbidden'); }
    public function bypassesPlatformRead(string $sql, array $frames): bool { throw new LogicException('Method forbidden'); }
    public function bypassesSelect(string $table, array $frames): bool { throw new LogicException('Method forbidden'); }
    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, \Illuminate\Database\Connection $connection): bool { throw new LogicException('Method forbidden'); }
}

$scope = new \App\Runtime\RegistrationScope;
$exemption = new ReviewExemption;
$snapshots = [];
foreach (['Files\\FilesServiceProvider', 'Contingent\\ContingentServiceProvider', null] as $provider) {
    $registry = new \Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry(static fn (string $class): bool => $class === ReviewExemption::class);
    $register = static fn () => $registry->register($exemption);
    $provider === null ? $register() : $scope->run($provider, $register);
    $snapshots[$provider ?? 'null'] = $registry->snapshot();
}
$checks = ['sql_scope_snapshots_identical' => count(array_unique(array_map('json_encode', $snapshots))) === 1, 'scope_restored_null' => $scope->current() === null];

// Demonstrate language loader-stack feasibility, not admitted product loading.
$before = spl_autoload_functions();
$foreignCalls = 0;
$sentinel = static function (string $class) use (&$foreignCalls): void { $foreignCalls++; };
spl_autoload_register($sentinel);
$baseline = spl_autoload_functions();
$window = static function (Closure $body): mixed {
    $original = spl_autoload_functions();
    $controlled = static function (string $class): never { throw new LogicException('Unmapped review request: '.$class); };
    try {
        foreach ($original as $callback) { spl_autoload_unregister($callback); }
        spl_autoload_register($controlled);
        return $body();
    } finally {
        foreach (spl_autoload_functions() as $callback) { spl_autoload_unregister($callback); }
        foreach ($original as $callback) { spl_autoload_register($callback); }
    }
};
$window(static fn () => true);
$checks['loader_success_exact_restoration'] = spl_autoload_functions() === $baseline;
try { $window(static fn () => class_exists('SelectedReview\\Unmapped')); } catch (LogicException $error) { $checks['unmapped_reason'] = $error->getMessage(); }
$checks['loader_exception_exact_restoration'] = spl_autoload_functions() === $baseline;
$checks['loader_nested_restoration'] = $window(static function () use ($window): bool {
    $parent = spl_autoload_functions();
    try { $window(static fn () => class_exists('SelectedReview\\NestedUnmapped')); } catch (LogicException) {}
    return spl_autoload_functions() === $parent;
});
$checks['loader_outer_restoration'] = spl_autoload_functions() === $baseline;
$checks['foreign_autoload_calls'] = $foreignCalls;
spl_autoload_unregister($sentinel);
$checks['probe_cleanup_exact_restoration'] = spl_autoload_functions() === $before;

$source = file_get_contents($root.'/Modules/Files/src/FilesServiceProvider.php');
$tokens = token_get_all($source, TOKEN_PARSE);
$checks['files_builtin_token_parse'] = count($tokens) > 0;
$checks['files_source_sha256'] = hash('sha256', $source);
echo json_encode(['php' => PHP_VERSION, 'checks' => $checks, 'scope_snapshots' => $snapshots, 'limits' => 'Sentinel exemption only; no actual owner construction/boot/methods. Loader language experiment only; no witness-parser/class-authority implementation or target execution.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
foreach ($checks as $key => $value) {
    if ($value === false || ($key === 'foreign_autoload_calls' && $value !== 0)) { exit(1); }
}
