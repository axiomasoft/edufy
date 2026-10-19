<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/** Read metadata as syntax; never boot Platform/Government or autoload their business classes in another service. */
function declaredAiPerimeter(): array
{
    $path = base_path('modules/platform/Platform/src/Infrastructure/Isolation/PerimeterModelList.php');
    if (! is_file($path)) {
        throw new RuntimeException('Perimeter metadata does not exist.');
    }
    $finder = new NodeFinder;
    $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(File::get($path));
    $methods = $finder->find($nodes, fn (Node $node): bool => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === 'explicitModels');
    if (count($methods) !== 1) {
        throw new RuntimeException('Expected one explicit perimeter metadata method.');
    }
    $returns = $finder->findInstanceOf($methods[0]->stmts, Node\Stmt\Return_::class);
    if (count($returns) !== 1 || ! $returns[0]->expr instanceof Node\Expr\Array_) {
        throw new RuntimeException('Perimeter metadata is not a literal list.');
    }
    $models = [];
    foreach ($returns[0]->expr->items as $item) {
        if (! $item?->value instanceof Node\Scalar\String_) {
            throw new RuntimeException('Perimeter metadata has a nonliteral model.');
        }
        $models[] = $item->value->value;
    }
    if ($models === []) {
        throw new RuntimeException('Empty perimeter metadata is not evidence.');
    }

    return array_values(array_unique($models));
}

/** @return list<string> Actual annotated native model declarations, including Domain/Sessions. */
function annotatedAiPerimeter(): array
{
    $models = [];
    $scanned = 0;
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    foreach (File::allFiles(base_path('modules/ai/AiCore/src/Domain')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $scanned++;
        $traverser = new NodeTraverser(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(File::get($file->getPathname())));
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Stmt\Class_::class) as $class) {
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if ($attribute->name->toString() === 'Edufy\Kernel\Lifecycle\PersonalData') {
                        $models[] = $class->namespacedName->toString();
                    }
                }
            }
        }
    }
    if ($scanned === 0 || $models === []) {
        throw new RuntimeException('Empty native PersonalData discovery is not evidence.');
    }

    return array_values(array_unique($models));
}

function sourcePerimeterHits(string $source, array $models): array
{
    return array_values(array_filter($models, static function (string $model) use ($source): bool {
        $short = substr($model, strrpos($model, '\\') + 1);

        return str_contains($source, $model) || preg_match('/\b'.preg_quote($short, '/').'\b/', $source) === 1;
    }));
}

it('retains every native AI PersonalData declaration in the explicit isolation metadata', function (): void {
    $models = declaredAiPerimeter();
    $native = annotatedAiPerimeter();
    foreach (['AiCore\Domain\Models\KnowledgeMapEntry', 'AiCore\Domain\Models\AiTaskPayload',
        'AiCore\Domain\Sessions\Models\AiSession', 'AiCore\Domain\Sessions\Models\AiVlmResult'] as $required) {
        expect(in_array($required, $models, true))->toBe(true);
        expect(in_array($required, $native, true))->toBe(true);
    }
    expect(array_values(array_diff($native, $models)))->toBe([]);
});

it('keeps Government production sources free of isolation perimeter model references', function (): void {
    $models = declaredAiPerimeter();
    $exemption = base_path('modules/government/Government/src/Infrastructure/Isolation/GovernmentPerimeterModelList.php');
    expect(is_file($exemption))->toBe(true);
    $scanned = 0;
    $violations = [];
    foreach (File::allFiles(base_path('modules/government/Government/src')) as $file) {
        if ($file->getExtension() !== 'php' || $file->getRealPath() === realpath($exemption)) {
            continue;
        }
        $scanned++;
        foreach (sourcePerimeterHits(File::get($file->getPathname()), $models) as $model) {
            $violations[] = $file->getPathname().' -> '.$model;
        }
    }
    expect($scanned > 0)->toBe(true)->and($violations)->toBe([]);
});

it('detects a deliberate perimeter reference including an imported alias', function (): void {
    $sample = '<?php namespace Gov\Bad; use AiCore\Domain\Models\KnowledgeMapEntry as K; class X { public function run() { return K::query()->count(); } }';
    expect(in_array('AiCore\Domain\Models\KnowledgeMapEntry', sourcePerimeterHits($sample, declaredAiPerimeter()), true))->toBe(true);
});
