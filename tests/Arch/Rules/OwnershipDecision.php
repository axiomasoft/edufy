<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

/** Maps a proved write target onto the module map. Reads never produce an error. */
final class OwnershipDecision
{
    public function __construct(private readonly TableOwnershipResolver $resolver) {}

    /**
     * @return null|array{identifier: string, message: string}
     */
    public function error(string $module, TableTarget $target): ?array
    {
        if ($target->kind === 'dynamic' || $target->kind === 'ambiguous') {
            return [
                'identifier' => 'edufy.tableOwnership.dynamic',
                'message' => "Table ownership: {$module} uses a dynamic table target; use a literal table owned by the module or an owner facade.",
            ];
        }

        if (! $target->isKnown()) {
            return [
                'identifier' => 'edufy.tableOwnership.dynamic',
                'message' => "Table ownership: {$module} uses a dynamic table target; use a literal table owned by the module or an owner facade.",
            ];
        }

        $table = $target->name;

        if (SqlTableReference::isSystemRelation($table)) {
            return null;
        }

        $violation = $this->resolver->tableAccessViolation($module, $table);

        if ($violation === null) {
            return null;
        }

        return [
            'identifier' => 'edufy.tableOwnership.foreign',
            'message' => "Table ownership: {$module} must not access {$table}; {$violation}.",
        ];
    }
}
