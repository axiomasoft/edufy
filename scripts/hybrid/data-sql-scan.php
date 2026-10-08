<?php

declare(strict_types=1);

// Tokenize supplied source only. No application autoload, filesystem source read,
// evaluation, or database connection. Virtual sources support mutation regressions.
require_once __DIR__.'/token-scan.php';

$files = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$result = [];
foreach ($files as $path => $source) {
    $scan = scanPhp($path, $source);
    $tokens = token_get_all($source);
    $offsets = [];
    $offset = 0;
    foreach ($tokens as $index => $token) {
        $offsets[$index] = $offset;
        $offset += strlen(is_array($token) ? $token[1] : $token);
    }
    $methods = [];
    foreach ($tokens as $index => $token) {
        if (! is_array($token) || $token[0] !== T_FUNCTION) {
            continue;
        }
        $name = null;
        $brace = null;
        for ($cursor = $index + 1; $cursor < count($tokens); $cursor++) {
            $next = $tokens[$cursor];
            if (is_array($next) && $next[0] === T_STRING && $name === null) {
                $name = $next[1];
            }
            if ($next === '(' && $name === null || $next === ';') {
                break;
            }
            if ($next === '{') {
                $brace = $cursor;
                break;
            }
        }
        if ($name === null || $brace === null) {
            continue;
        }
        $depth = 1;
        for ($cursor = $brace + 1; $cursor < count($tokens); $cursor++) {
            $next = $tokens[$cursor];
            if ($next === '{' || is_array($next) && in_array($next[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif ($next === '}') {
                $depth--;
                if ($depth === 0) {
                    $methods[] = ['name' => $name, 'start' => $offsets[$index], 'end' => $offsets[$cursor] + 1];
                    break;
                }
            }
        }
    }
    $result[$path] = ['calls' => array_values(array_filter($scan['calls'], static fn (array $call): bool => in_array($call['name'], ['statement', 'unprepared', 'select', 'selectOne', 'cursor', 'affectingStatement', 'insert', 'update', 'delete', 'raw', 'exec'], true))), 'methods' => $methods];
}
echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
