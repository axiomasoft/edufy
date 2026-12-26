<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags hardcoded privileged role slugs outside seeders/catalogs/tests.
 *
 * @implements Rule<String_>
 */
final class NoHardcodedRoleSlugRule implements Rule
{
    /** @var list<string> */
    private const array PRIVILEGED_SLUGS = ['superadmin', 'super_admin', 'root_admin', 'platform_owner'];

    public function getNodeType(): string
    {
        return String_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();
        if (str_contains($file, '/tests/') || str_contains($file, '/database/seeders/')) {
            return [];
        }
        if (in_array(strtolower($node->value), self::PRIVILEGED_SLUGS, true)) {
            return [RuleErrorBuilder::message("Hardcoded privileged role slug '{$node->value}' is forbidden outside seeders.")->identifier('edufy.noHardcodedRoleSlug')->build()];
        }

        return [];
    }
}
