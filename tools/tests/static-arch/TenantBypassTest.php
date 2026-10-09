<?php

use EdufyTools\StaticArch\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

it('allows tenancy bypass and raw settings access only at named Platform write sites', function (): void {
    // Review A F1/F2 (owner decisions R1/R2): the school scope, the named state machine and the session hygiene are
    // chassis now, so the chassis sources are scanned too (the former modules/platform paths no longer exist).
    $allowlist = [
        'packages/kernel/src/Tenancy/BelongsToSchoolScope.php' => ['getQuery'],
        'packages/runtime/src/StateMachine/NamedStateMachine.php' => ['toBase'],
        // A3.2 session hygiene of a pooled PostgreSQL connection (RESET ALL / unlock / search_path); no tenant rows
        'packages/runtime/src/Database/ConnectionHygiene.php' => ['getRawPdo', 'unprepared', 'getPdo'],
    ];
    $settingsWriter = 'modules/platform/Platform/src/Infrastructure/Settings/CachedSettingsRepository.php';
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];

    $files = [...File::allFiles(base_path('modules')), ...File::allFiles(base_path('packages/kernel/src')), ...File::allFiles(base_path('packages/runtime/src'))];
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/')) {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        $nodes = $parser->parse(File::get($file->getPathname()));

        foreach ($finder->findInstanceOf($nodes, Node\Expr::class) as $node) {
            if (! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\StaticCall) {
                continue;
            }

            if (! $node->name instanceof Node\Identifier) {
                $violations[] = "{$path}: dynamic method may bypass tenancy";

                continue;
            }

            $method = $node->name->toString();

            if (in_array(strtolower($method), ['withoutglobalscope', 'withoutglobalscopes', 'alltenants', 'newquerywithoutscopes', 'newmodelquery', 'tobase', 'getquery', 'getpdo', 'getreadpdo', 'getrawpdo', 'unprepared', 'selectraw', 'whereraw', 'orwhereraw', 'joinraw'], true)
                && ! in_array($method, $allowlist[$path] ?? [], true)) {
                $violations[] = "{$path}: {$method} outside tenancy allowlist";
            }

            if ($method === 'table' && $node->args !== [] && $node->args[0]->value instanceof Node\Scalar\String_
                && $node->args[0]->value->value === 'set_values' && $path !== $settingsWriter) {
                $violations[] = "{$path}: raw set_values outside SettingsPort writer";
            }
        }
    }

    // A5.2 port: findings that already existed when the rule was ported (the root test had stopped scanning when Modules/
    // moved to modules/). Exact "path: method" pins — the list may only shrink; owners remove them in the named iteration.
    $baseline = [
        // residual foreign SQL into commerce bil_credit_entries (A5.1 ledger: blocked) — C4.2
        'modules/ai/AiCore/src/Application/Reconciliation/ReconcileCreditBijection.php: selectRaw outside tenancy allowlist',
        'modules/ai/AiCore/src/Infrastructure/Billing/EloquentAiTaskCreditScan.php: selectRaw outside tenancy allowlist',
        // own-table whereExists(selectRaw('1')) in a detector — C5.2
        'modules/community/Social/src/Infrastructure/Detectors/PromotedWithoutPendingDetector.php: selectRaw outside tenancy allowlist',
        // A3.2 maintenance catalog probe on pg_catalog.pg_class (current_schema()), no tenant rows — decision A5.2-6
        'modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php: whereRaw outside tenancy allowlist',
    ];
    expect(array_values(array_diff($violations, $baseline)))->toBe([]);
});
