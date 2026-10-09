<?php

declare(strict_types=1);

$root = '/app';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'PhpParser\\')) { require $root.'/vendor/nikic/php-parser/lib/'.str_replace('\\', '/', $class).'.php'; }
});
require $root.'/scripts/hybrid/source-symbols.php';
require $root.'/scripts/hybrid/source-di.php';
function canonical(mixed $value): string {
    $normalize = static function (mixed $value) use (&$normalize): mixed {
        if (is_object($value) || is_array($value) && ! array_is_list($value)) { $value = (array) $value; ksort($value); return (object) array_map($normalize, $value); }
        return is_array($value) ? array_map($normalize, $value) : $value;
    };
    return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
$manifest = json_decode(file_get_contents($root.'/architecture/manifests/composition.json'), true, flags: JSON_THROW_ON_ERROR);
$recipes = json_decode(file_get_contents($root.'/architecture/composition/runtime-di-bindings.json'), true, flags: JSON_THROW_ON_ERROR)['recipes'];
$parser = (new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$records = []; $blocked = []; $sourceHashes = [];
$origins = [];
foreach ($manifest['records'] as $record) {
    if ($record['kind'] === 'provider') { $origins[$record['target']] = ['path' => $record['source']['path'], 'processes' => $record['processes']]; }
}
$origins['Illuminate\\Foundation\\Configuration\\ApplicationBuilder'] = ['path' => 'vendor/laravel/framework/src/Illuminate/Foundation/Configuration/ApplicationBuilder.php', 'processes' => ['http', 'worker', 'scheduler', 'console', 'realtime']];
$origins['<bootstrap>'] = ['path' => 'bootstrap/app.php', 'processes' => ['http', 'worker', 'scheduler', 'console', 'realtime']];
foreach ($origins as $provider => $source) {
    $path = $source['path'];
    if (str_contains(strtolower($path), 'insiders') || basename($path) === '.env') { throw new RuntimeException('Forbidden extraction path.'); }
    $bytes = file_get_contents($root.'/'.$path); $hash = hash('sha256', $bytes); $sourceHashes[$path] = $hash;
    $names = new PhpParser\NodeTraverser; $names->addVisitor(new PhpParser\NodeVisitor\NameResolver);
    $nodes = $names->traverse($parser->parse($bytes));
    $visitor = new SourceDI($path, $hash, $bytes); $walk = new PhpParser\NodeTraverser; $walk->addVisitor($visitor); $walk->traverse($nodes);
    foreach ($visitor->registrations as $row) {
        if (! in_array($row['api'], ['bind', 'singleton', 'scoped', 'alias'], true)) { continue; }
        if (! in_array($row['receiver'], ['$this->app', '$app'], true)) { continue; }
        if ($provider !== '<bootstrap>' && ! str_starts_with($row['enclosing_symbol'], $provider.'::')) { continue; }
        if ($row['abstract'] === null || $row['concrete_kind'] === null || $row['api'] === 'alias' && $row['concrete'] === null) { $blocked[] = ['provider' => $provider, 'registration' => $row, 'reason' => 'nonliteral_registration_requires_finite_source_expansion']; continue; }
        if (array_filter($recipes, static fn (array $recipe): bool => $recipe['api'] === $row['api'] && $recipe['abstract'] === $row['abstract'] && $recipe['enclosing_symbol'] === $row['enclosing_symbol'])) { continue; }
        $kind = $row['api'] === 'alias' ? 'alias' : 'binding'; $actualProvider = $provider === '<bootstrap>' ? 'Illuminate\\Foundation\\Configuration\\ApplicationBuilder' : $provider;
        $id = 'source.'.$kind.'.'.substr(hash('sha256', canonical([$actualProvider, $row['enclosing_symbol'], $row['api'], $row['abstract'], $row['concrete']])), 0, 24);
        $value = ['id' => $id, 'a1_ids' => [], 'kind' => $kind, 'processes' => $source['processes'], 'target' => $kind === 'alias' ? $row['concrete'] : $row['abstract'],
            'source' => ['path' => $path, 'sha256' => $hash, 'symbol' => $row['enclosing_symbol']], 'disposition' => 'active', 'capability' => null, 'depends_on' => [], 'provider' => $actualProvider];
        if ($kind === 'alias') { $value['class'] = $row['abstract']; }
        else { $value['abstract'] = $row['abstract']; $value['lifetime'] = $row['api']; if ($row['concrete'] !== null) { $value['concrete'] = $row['concrete']; } }
        $records[$id] = ['record' => $value, 'registration' => $row];
    }
    if ($provider === 'Illuminate\\Foundation\\Providers\\ArtisanServiceProvider') {
        foreach (['commands', 'devCommands'] as $field) {
            $property = $visitor->propertyMaps[$provider.'::$'.$field] ?? null;
            if ($property === null) { throw new RuntimeException('Missing literal Artisan map.'); }
            foreach ($property['items'] as $name => $class) {
                if (isset($visitor->methods[$provider.'::register'.$name.'Command'])) { continue; }
                $id = 'source.binding.'.substr(hash('sha256', canonical([$provider, 'registerCommands', $class])), 0, 24);
                $records[$id] = ['record' => ['id' => $id, 'a1_ids' => [], 'kind' => 'binding', 'processes' => $source['processes'], 'target' => $class,
                    'source' => ['path' => $path, 'sha256' => $hash, 'symbol' => $provider.'::$'.$field], 'disposition' => 'active', 'capability' => null, 'depends_on' => [],
                    'provider' => $provider, 'abstract' => $class, 'concrete' => $class, 'lifetime' => 'singleton'], 'property' => $property['descriptor']];
            }
        }
    }
    foreach ($visitor->propertyMaps as $symbol => $property) {
        if ((! str_ends_with($symbol, '$bindings') && ! str_ends_with($symbol, '$singletons')) || ! str_starts_with($symbol, $provider.'::')) { continue; }
        foreach ($property['items'] as $abstract => $concrete) {
            $api = str_ends_with($symbol, '$singletons') ? 'singleton' : 'bind';
            $id = 'source.binding.'.substr(hash('sha256', canonical([$provider, $symbol, $api, $abstract, $concrete])), 0, 24);
            $records[$id] = ['record' => ['id' => $id, 'a1_ids' => [], 'kind' => 'binding', 'processes' => $source['processes'], 'target' => $abstract,
                'source' => ['path' => $path, 'sha256' => $hash, 'symbol' => $symbol], 'disposition' => 'active', 'capability' => null, 'depends_on' => [],
                'provider' => $provider, 'abstract' => $abstract, 'concrete' => $concrete, 'lifetime' => $api], 'property' => $property['descriptor']];
        }
    }
}
ksort($records); ksort($sourceHashes);
echo json_encode(['mode' => 'pure_source_record_proposals', 'product_autoload' => false, 'authority_acceptance' => false,
    'recipe_count' => count($recipes), 'proposals' => $records, 'blocked_nonliteral' => $blocked, 'source_hashes' => $sourceHashes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
