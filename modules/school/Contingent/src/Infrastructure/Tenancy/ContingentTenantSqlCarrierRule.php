<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Tenancy;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A transfer belongs to two schools: every statement is scoped to "from or to" the current school, through scoped
 * models or a named state-machine edge (former inline checkTransfer of the platform guard, review A F1).
 */
final class ContingentTenantSqlCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['idt_student_transfers'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        $school = $tenant->key()->storedId();
        if ($school === null) {
            throw new LogicException('Transfer SQL requires an explicit school.');
        }
        $scoped = false;
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? '';
            $scoped = $scoped || in_array($class, [Builder::class, Model::class], true)
                || ($class !== '' && is_a($class, StateMachinePort::class, true) && in_array($frame['function'] ?? '', ['writeStatus', 'writeState'], true));
        }
        if (! $scoped) {
            throw new LogicException('Raw transfer access is forbidden.');
        }
        if (preg_match('/^\s*insert/i', $sql) === 1) {
            if (preg_match('/^insert into "idt_student_transfers" \((.*?)\) values (.*)$/is', $sql, $insert) !== 1) {
                throw new LogicException('Transfer insert requires bound VALUES.');
            }
            $columns = array_map(static fn (string $column): string => trim($column, ' "'), explode(',', $insert[1]));
            $from = array_search('from_school_id', $columns, true);
            $to = array_search('to_school_id', $columns, true);
            foreach (array_chunk($bindings, count($columns)) as $row) {
                if (($from === false || ($row[$from] ?? null) !== $school) && ($to === false || ($row[$to] ?? null) !== $school)) {
                    throw new LogicException('Transfer insert is outside both schools.');
                }
            }

            return true;
        }
        $pattern = '/\("idt_student_transfers"\."from_school_id" = \? or "idt_student_transfers"\."to_school_id" = \?\)/i';
        if (preg_match_all($pattern, $sql, $predicates, PREG_OFFSET_CAPTURE) !== 1) {
            throw new LogicException('Transfer requires its exact two-school scope.');
        }
        $remaining = preg_replace($pattern, '', $sql);
        if ($remaining === null) {
            throw new LogicException('Transfer SQL could not be normalized.');
        }
        preg_match_all('/\b(?:from|join|update)\s+"?idt_student_transfers"?/i', $sql, $occurrences);
        if (count($occurrences[0]) !== 1 || preg_match("/\b(or|union|with)\b|'/i", $remaining) === 1) {
            throw new LogicException('Ambiguous transfer SQL is forbidden.');
        }
        $binding = substr_count(substr($sql, 0, $predicates[0][0][1]), '?');
        foreach ([$bindings[$binding] ?? null, $bindings[$binding + 1] ?? null] as $schoolId) {
            if ($schoolId !== null && ! is_string($schoolId)) {
                throw new LogicException('School binding must be a string or null.');
            }
            TenantKey::assertColumn($tenant, $schoolId);
        }

        return true;
    }
}
