<?php

declare(strict_types=1);

namespace Edufy\Kernel\StateMachine;

use LogicException;

/** Allows status writes only from a StateMachinePort implementation's writeStatus/writeState edge. */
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
                if (isset($frame['class']) && is_a($frame['class'], StateMachinePort::class, true) && in_array($frame['function'], ['writeStatus', 'writeState'], true)) {
                    return;
                }
            }

            throw new LogicException('Прямой UPDATE status вне именованного ребра запрещён.');
        }
    }
}
