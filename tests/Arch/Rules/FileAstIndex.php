<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/** Parent-linked parse of one file, so migration helpers resolve under PHPStan. */
final class FileAstIndex
{
    /** @var array<string, self> */
    private static array $files = [];

    /** @var array<string, array<int, Expr>> */
    private array $byPosition = [];

    public static function forFile(string $file): self
    {
        return self::$files[$file] ??= new self($file);
    }

    public function mirror(Expr $expr): ?Expr
    {
        $position = $expr->getStartFilePos();

        if ($position < 0) {
            return null;
        }

        return $this->byPosition[$expr::class][$position] ?? null;
    }

    private function __construct(string $file)
    {
        $contents = file_get_contents($file);

        if ($contents === false) {
            return;
        }

        $parser = (new ParserFactory)->createForHostVersion();
        $ast = $parser->parse($contents) ?? [];
        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $traverser->addVisitor(new ParentConnectingVisitor);
        $this->index($traverser->traverse($ast));
    }

    /** @param array<int, Node|null> $nodes */
    private function index(array $nodes): void
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node) {
                continue;
            }

            if ($node instanceof Expr && $node->getStartFilePos() >= 0) {
                $this->byPosition[$node::class][$node->getStartFilePos()] = $node;
            }

            foreach ($node->getSubNodeNames() as $subName) {
                $value = $node->$subName;

                if ($value instanceof Node) {
                    $this->index([$value]);
                } elseif (is_array($value)) {
                    $this->index($value);
                }
            }
        }
    }
}
