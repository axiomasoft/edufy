<?php
declare(strict_types=1);
$root = getcwd();
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'PhpParser\\')) {
        $path = $root.'/vendor/nikic/php-parser/lib/PhpParser/'.str_replace('\\', '/', substr($class, 10)).'.php';
        if (is_file($path)) require $path;
    }
});
$parser = (new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$finder = new PhpParser\NodeFinder;
$inventory = json_decode(file_get_contents(__DIR__.'/../resume-owner-closures/owned-source-frozen-input.json'), true);
$result = ['methods' => [], 'constructor_effects' => [], 'parse_errors' => []];
foreach ($inventory as $path => $hash) {
    try {
        $bytes = file_get_contents($path);
        $nodes = $parser->parse($bytes);
        $traverser = new PhpParser\NodeTraverser;
        $traverser->addVisitor(new PhpParser\NodeVisitor\NameResolver);
        $nodes = $traverser->traverse($nodes);
        foreach ($finder->findInstanceOf($nodes, PhpParser\Node\Stmt\Class_::class) as $class) {
            if (!$class->name) continue;
            foreach ($class->getMethods() as $method) {
                if ($method->stmts === null) continue;
                $body = substr($bytes, $method->getStartFilePos(), $method->getEndFilePos() - $method->getStartFilePos() + 1);
                $name = (string) $method->name;
                $calls = [];
                foreach ($finder->findInstanceOf($method->stmts, PhpParser\Node\Expr::class) as $expression) {
                    if ($expression instanceof PhpParser\Node\Expr\StaticCall) {
                        $calls[] = ['kind' => 'static', 'line' => $expression->getStartLine(), 'class' => $expression->class instanceof PhpParser\Node\Name ? (string)$expression->class : '<dynamic>', 'method' => $expression->name instanceof PhpParser\Node\Identifier ? (string)$expression->name : '<dynamic>'];
                    } elseif ($expression instanceof PhpParser\Node\Expr\MethodCall && $expression->name instanceof PhpParser\Node\Identifier) {
                        $calls[] = ['kind' => 'method', 'line' => $expression->getStartLine(), 'method' => (string)$expression->name];
                    } elseif ($expression instanceof PhpParser\Node\Expr\New_ && $expression->class instanceof PhpParser\Node\Name) {
                        $calls[] = ['kind' => 'new', 'line' => $expression->getStartLine(), 'class' => (string)$expression->class];
                    }
                }
                $row = ['path' => $path, 'class' => (string)$class->namespacedName, 'method' => $name, 'line' => $method->getStartLine(), 'public' => $method->isPublic(), 'guarded' => str_contains($body, 'Admission::require('), 'calls' => $calls];
                $result['methods'][] = $row;
                if ($name === '__construct' && $calls) $result['constructor_effects'][] = $row;
            }
        }
    } catch (Throwable $error) { $result['parse_errors'][] = [$path, $error->getMessage()]; }
}
file_put_contents(__DIR__.'/static-scan.json', json_encode($result, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode(['methods' => count($result['methods']), 'parse_errors' => $result['parse_errors'], 'constructor_effects' => $result['constructor_effects']], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
