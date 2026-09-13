<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

it('rejects implicit membership school selection and scope bypass in module source', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];
    foreach (File::allFiles(base_path('Modules')) as $file) {
        if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/')) {
            continue;
        }
        $nodes = $parser->parse(File::get($file->getPathname()));
        foreach ($finder->findInstanceOf($nodes, Node\Expr::class) as $node) {
            if (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier && in_array(strtolower($node->name->toString()), ['withoutglobalscopes', 'withoutglobalscope', 'newquerywithoutscopes', 'newmodelquery'], true)) {
                $violations[] = $file->getPathname().': scope bypass';
            }
            if (($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\MethodCall) && $node->name instanceof Node\Identifier && in_array(strtolower($node->name->toString()), ['school', 'school_id', 'schoolid'], true)) {
                foreach ($finder->findInstanceOf([$node->var], Node\Expr::class) as $inner) {
                    if (($inner instanceof Node\Expr\MethodCall && $inner->name instanceof Node\Identifier && in_array(strtolower($inner->name->toString()), ['first', 'firstorfail', 'sole', 'value'], true)) || ($inner instanceof Node\Expr\ArrayDimFetch && $inner->dim instanceof Node\Scalar\Int_ && $inner->dim->value === 0)) {
                        $violations[] = $file->getPathname().': implicit school';
                    }
                }
            }
        }
    }
    expect($violations)->toBe([]);
});
