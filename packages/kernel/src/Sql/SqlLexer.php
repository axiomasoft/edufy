<?php

declare(strict_types=1);

namespace Edufy\Kernel\Sql;

/**
 * Lightweight PostgreSQL lexer stripping comments and string literals safely before SQL scanning.
 */
final class SqlLexer
{
    #[\NoDiscard]
    public static function stripCommentsAndLiterals(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            // line comment
            if ($ch === '-' && $next === '-') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= ' ';

                continue;
            }
            // block comment
            if ($ch === '/' && $next === '*') {
                $i += 2;
                while ($i + 1 < $len && ! ($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i += 2;
                $out .= ' ';

                continue;
            }
            // single-quoted string
            if ($ch === "'") {
                $i++;
                while ($i < $len) {
                    if ($sql[$i] === "'" && $i + 1 < $len && $sql[$i + 1] === "'") {
                        $i += 2;

                        continue;
                    }
                    if ($sql[$i] === "'") {
                        $i++;
                        break;
                    }
                    $i++;
                }
                $out .= " '' ";

                continue;
            }
            // dollar-quoted string
            if ($ch === '$' && preg_match('/\G\$[A-Za-z_0-9]*\$/A', $sql, $m, 0, $i) === 1) {
                $tag = $m[0];
                $end = strpos($sql, $tag, $i + strlen($tag));
                $i = $end === false ? $len : $end + strlen($tag);
                $out .= " '' ";

                continue;
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }
}
