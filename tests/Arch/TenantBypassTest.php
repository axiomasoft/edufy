<?php

use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

it('allows tenancy bypass and raw settings access only at named Platform write sites', function (): void {
    $allowlist = [
        'modules/platform/Platform/src/Infrastructure/Tenancy/BelongsToSchoolScope.php' => ['getQuery'],
        'modules/platform/Platform/src/Infrastructure/StateMachine/NamedStateMachine.php' => ['toBase'],
    ];
    $settingsWriter = 'modules/platform/Platform/src/Infrastructure/Settings/CachedSettingsRepository.php';
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];

    foreach (File::allFiles(base_path('Modules')) as $file) {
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

    expect($violations)->toBe([]);
});
