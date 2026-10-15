<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

// C4.1 (relocated from tests/Arch/LedgerWritePathTest.php): bil_credit_entries is commerce-owned; other services
// cannot reach it (owner schema, isolation + db roles), so the scan covers every commerce module source.
it('permits credit entry writes only through AppendEntry', function (): void {
    $repo = dirname(__DIR__, 6);
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];
    $scanned = 0;
    foreach (File::allFiles($repo.'/modules/commerce') as $file) {
        $path = str_replace($repo.'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/')) {
            continue;
        }
        $scanned++;
        $traverser = new NodeTraverser(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(File::get($file->getPathname())));
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassMethod::class) as $method) {
            if ($path === 'modules/commerce/Billing/src/Application/Ledger/AppendEntry.php' && $method->name->toString() === 'insert') {
                continue;
            }
            if ($path === 'modules/commerce/Billing/src/Application/Ledger/BackfillLedgerSeq.php') {
                continue;
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Expr::class) as $call) {
                if (! $call instanceof Node\Expr\MethodCall && ! $call instanceof Node\Expr\StaticCall) {
                    continue;
                }
                if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                    continue;
                }
                $root = $call;
                while ($root instanceof Node\Expr\MethodCall) {
                    $root = $root->var;
                }
                if (! $root instanceof Node\Expr\StaticCall || ! $root->class instanceof Node\Name) {
                    continue;
                }
                $model = $root->class->toString() === 'Billing\\Domain\\Models\\CreditEntry';
                $table = $root->name instanceof Node\Identifier && $root->name->toString() === 'table' && isset($root->args[0]) && $root->args[0]->value instanceof Node\Scalar\String_ && $root->args[0]->value->value === 'bil_credit_entries';
                if ($model || $table) {
                    $violations[] = $path.':'.$call->getStartLine();
                }
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Scalar\String_::class) as $literal) {
                if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?bil_credit_entries/i', $literal->value)) {
                    $violations[] = $path.':'.$literal->getStartLine();
                }
            }
        }
    }
    expect($scanned)->toBeGreaterThan(0)
        ->and($violations)->toBe([]);
});
