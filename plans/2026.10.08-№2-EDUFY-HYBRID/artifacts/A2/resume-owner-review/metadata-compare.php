<?php
declare(strict_types=1);
spl_autoload_register(static function(string $class): void {
    if (str_starts_with($class, 'PhpParser\\')) require getcwd().'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\', '/', substr($class, 10)).'.php';
});
$parser = (new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$printer = new PhpParser\PrettyPrinter\Standard;
$finder = new PhpParser\NodeFinder;
$pureMethods = ['transitions', 'creation', 'definitions', 'key', 'model', 'mechanism', 'settingKey', 'guards', 'descriptor'];
$collect = static function (string $bytes) use ($parser, $finder, $printer, $pureMethods): array {
    $nodes = $parser->parse($bytes);
    $traverser = new PhpParser\NodeTraverser;
    $traverser->addVisitor(new PhpParser\NodeVisitor\NameResolver);
    $traverser->addVisitor(new class extends PhpParser\NodeVisitorAbstract {
        public function leaveNode(PhpParser\Node $node) {
            if ($node instanceof PhpParser\Node\Expr\StaticCall && $node->class instanceof PhpParser\Node\Name && $node->name instanceof PhpParser\Node\Identifier
                && str_ends_with((string)$node->class, '\\Composition\\OwnerAdmission') && (string)$node->name === 'resolve') return $node->args[0]->value;
            return null;
        }
    });
    $nodes = $traverser->traverse($nodes);
    $result = [];
    foreach ($finder->findInstanceOf($nodes, PhpParser\Node\Stmt\Class_::class) as $class) {
        if (!$class->name) continue;
        foreach ($class->getMethods() as $method) {
            if ($method->stmts !== null && in_array((string)$method->name, $pureMethods, true)) $result[(string)$class->namespacedName.'::'.$method->name] = $printer->prettyPrint($method->stmts);
        }
    }
    return $result;
};
$matches = [];
$differences = [];
foreach (json_decode(file_get_contents(__DIR__.'/../resume-owner-closures/owned-source-frozen-input.json'), true) as $path => $hash) {
    $process = proc_open(['git', 'show', 'HEAD:'.$path], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $baseline = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) continue;
    $old = $collect($baseline);
    $new = $collect(file_get_contents($path));
    foreach ($old as $method => $body) {
        if (($new[$method] ?? null) === $body) $matches[] = [$path, $method];
        else $differences[] = ['path' => $path, 'method' => $method, 'before' => $body, 'after' => $new[$method] ?? null];
    }
}
file_put_contents(__DIR__.'/metadata-preservation.json', json_encode(['baseline' => trim(shell_exec('git rev-parse HEAD')), 'normalization' => 'AST FQN resolution and OwnerAdmission::resolve(x,contract) => x; bodies only', 'matched' => $matches, 'differences' => $differences], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['matched' => count($matches), 'differences' => $differences], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
