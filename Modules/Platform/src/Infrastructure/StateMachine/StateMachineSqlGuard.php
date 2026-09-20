<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use LogicException;

final readonly class StateMachineSqlGuard
{
    public function __construct(private StateMachineRegistry $registry) {}

    public function check(string $sql): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;

        foreach ($this->registry->tables() as $table) {
            if (! preg_match('/\bupdate\s+(?:only\s+)?(?:"?\w+"?\.)?"?'.preg_quote($table, '/').'"?(?:\s+(?:as\s+)?"?[a-z_][a-z0-9_]*"?)?\s+set\s+(.*?)(?:\bwhere\b|$)/is', $sql, $match)
                || ! preg_match('/\b('.implode('|', $this->registry->fields($table)).')\b/i', $match[1])) {
                continue;
            }

            if ($this->registry->allowsStatusWriteBypass()) {
                return;
            }

            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? null) === NamedStateMachine::class && in_array($frame['function'], ['writeStatus', 'writeState'], true)) {
                    return;
                }
            }

            throw new LogicException('Прямой UPDATE status вне именованного ребра запрещён.');
        }
    }
}
