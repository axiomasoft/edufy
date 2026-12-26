<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Bans markTestSkipped / markTestIncomplete and SQLite in tests (S18).
 *
 * @implements Rule<Node>
 */
final class BanMarkTestSkippedAndSqliteRule implements Rule
{
    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();
        if (! str_contains($file, '/tests/') && ! str_ends_with($file, 'Test.php')) {
            return [];
        }

        if ($node instanceof MethodCall && $node->name instanceof Identifier) {
            $name = $node->name->toString();
            if ($name === 'markTestSkipped' || $name === 'markTestIncomplete') {
                return [RuleErrorBuilder::message("Test call {$name}() is forbidden (S18).")->identifier('edufy.noSkippedTest')->build()];
            }
        }

        if ($node instanceof String_) {
            $val = strtolower($node->value);
            if ($val === 'sqlite' || $val === ':memory:' || str_starts_with($val, 'pdo_sqlite')) {
                return [RuleErrorBuilder::message('SQLite test database is forbidden; use PostgreSQL 19 (S07/S18).')->identifier('edufy.noSqlite')->build()];
            }
        }

        return [];
    }
}
