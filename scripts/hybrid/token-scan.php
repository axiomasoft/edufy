<?php

declare(strict_types=1);

// Offline lexical discovery. Never loads Composer, application code or a database.
// This is a token scanner, not a PHP AST, type inference engine or call graph.

function scanPhp(string $path, string $code): array
{
    $tokens = [];
    $line = 1;
    foreach (token_get_all($code) as $token) {
        $id = is_array($token) ? $token[0] : 0;
        $text = is_array($token) ? $token[1] : $token;
        $start = is_array($token) ? $token[2] : $line;
        $line = $start + substr_count($text, "\n");
        if (! in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
            $tokens[] = ['id' => $id, 'text' => $text, 'line' => $start];
        }
    }
    $out = ['path' => $path, 'sha256' => hash('sha256', $code), 'namespace' => '', 'imports' => [], 'declarations' => [], 'references' => [], 'typed_symbols' => [], 'calls' => [], 'strings' => [], 'dynamic_operations' => []];
    $namespace = '';
    $aliases = [];
    $skip = [];
    $depth = 0;
    $namespaceDepth = 0;
    $nameIds = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    $count = count($tokens);
    $resolve = static function (string $name) use (&$namespace, &$aliases): string {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        if (str_starts_with(strtolower($name), 'namespace\\')) {
            return trim($namespace.'\\'.substr($name, 10), '\\');
        }
        $parts = explode('\\', $name);
        $alias = $aliases[strtolower($parts[0])] ?? null;
        if ($alias !== null) {
            array_shift($parts);
            return $alias.($parts === [] ? '' : '\\'.implode('\\', $parts));
        }
        return trim($namespace.'\\'.$name, '\\');
    };
    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];
        $previous = $tokens[$i - 1] ?? ['id' => 0, 'text' => ''];
        $next = $tokens[$i + 1] ?? ['id' => 0, 'text' => ''];
        if ($t['id'] === T_NAMESPACE) {
            $namespace = '';
            $aliases = [];
            for ($j = $i + 1; $j < $count && ! in_array($tokens[$j]['text'], [';', '{'], true); $j++) {
                $namespace .= $tokens[$j]['text'];
                $skip[$j] = true;
            }
            $namespaceDepth = $depth + (($tokens[$j]['text'] ?? '') === '{' ? 1 : 0);
            $out['namespace'] = $namespace;
        }
        if ($t['id'] === T_USE && $depth === $namespaceDepth && $next['text'] !== '(') {
            $parts = [];
            for ($j = $i + 1; $j < $count && $tokens[$j]['text'] !== ';'; $j++) {
                $parts[] = $tokens[$j];
                $skip[$j] = true;
            }
            $skip[$i] = true;
            $defaultKind = 'class';
            if (in_array($parts[0]['id'] ?? 0, [T_FUNCTION, T_CONST], true)) {
                $defaultKind = array_shift($parts)['text'];
            }
            $groupAt = null;
            foreach ($parts as $n => $part) {
                if ($part['text'] === '{') { $groupAt = $n; break; }
            }
            $prefix = '';
            if ($groupAt !== null) {
                $prefix = implode('', array_column(array_slice($parts, 0, $groupAt), 'text'));
                $parts = array_slice($parts, $groupAt + 1, -1);
            }
            $entries = [[]];
            foreach ($parts as $part) {
                if ($part['text'] === ',') { $entries[] = []; } else { $entries[array_key_last($entries)][] = $part; }
            }
            foreach ($entries as $entry) {
                if ($entry === []) { continue; }
                $kind = $defaultKind;
                if (in_array($entry[0]['id'], [T_FUNCTION, T_CONST], true)) { $kind = array_shift($entry)['text']; }
                $as = null;
                foreach ($entry as $n => $part) { if ($part['id'] === T_AS) { $as = $n; break; } }
                $name = ltrim($prefix.implode('', array_column($as === null ? $entry : array_slice($entry, 0, $as), 'text')), '\\');
                $segments = explode('\\', $name);
                $alias = $as === null ? end($segments) : $entry[$as + 1]['text'];
                if ($kind === 'class') { $aliases[strtolower($alias)] = $name; }
                $out['imports'][] = ['name' => $name, 'alias' => $alias, 'kind' => $kind, 'line' => $entry[0]['line']];
            }
        }
        if ($t['text'] === '{') { $depth++; }
        if ($t['text'] === '}') { $depth--; }
        if (isset($skip[$i])) { continue; }
        if ($t['id'] === T_NEW && $next['text'] === '(' && ! in_array($previous['id'], [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION], true)) {
            // PHP permits new ($policy->model()) and constructor args after that
            // expression. Preserve the whole balanced target without executing it.
            $end = $i + 1;
            $balance = 0;
            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j]['text'] === '(') { $balance++; }
                if ($tokens[$j]['text'] === ')' && --$balance === 0) { $end = $j; break; }
            }
            if (($tokens[$end + 1]['text'] ?? '') === '(') {
                $balance = 0;
                for ($j = $end + 1; $j < $count; $j++) {
                    if ($tokens[$j]['text'] === '(') { $balance++; }
                    if ($tokens[$j]['text'] === ')' && --$balance === 0) { $end = $j; break; }
                }
            }
            $out['dynamic_operations'][] = ['kind' => 'dynamic_new_expression', 'line' => $t['line'], 'end_line' => $tokens[$end]['line'], 'expression' => implode(' ', array_column(array_slice($tokens, $i, $end - $i + 1), 'text'))];
        }
        if (($t['id'] === T_NEW && $next['id'] === T_VARIABLE) || ($t['id'] === T_VARIABLE && $next['id'] === T_DOUBLE_COLON)) {
            $fragment = [];
            for ($j = $i; $j < min($count, $i + 24) && $tokens[$j]['text'] !== ';'; $j++) { $fragment[] = $tokens[$j]['text']; }
            $kind = $t['id'] === T_NEW ? 'dynamic_new' : (strtolower($tokens[$i + 2]['text'] ?? '') === 'class' ? 'dynamic_class_name' : 'dynamic_static_access');
            $out['dynamic_operations'][] = ['kind' => $kind, 'line' => $t['line'], 'expression' => implode(' ', $fragment)];
        }
        if (in_array($t['id'], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) && $previous['id'] !== T_DOUBLE_COLON && $next['id'] === T_STRING) {
            $out['declarations'][] = ['name' => trim($namespace.'\\'.$next['text'], '\\'), 'kind' => strtolower(substr(token_name($t['id']), 2)), 'line' => $next['line']];
            $skip[$i + 1] = true;
        }
        if ($t['id'] === T_CONSTANT_ENCAPSED_STRING) {
            $body = substr($t['text'], 1, -1);
            // Decode PHP's escaped backslash/quote without eval or interpolation.
            $value = str_replace(['\\\\', "\\'", '\\"'], ['\\', "'", '"'], $body);
            $out['strings'][] = ['value' => $value, 'line' => $t['line']];
            if (preg_match('/^(?:\\\\)?[A-Z][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+$/D', $value)) {
                $out['references'][] = ['name' => ltrim($value, '\\'), 'kind' => 'class_string_candidate', 'line' => $t['line'], 'member' => null];
            }
        }
        if (in_array($t['id'], $nameIds, true)) {
            $methodName = in_array($previous['id'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
            $namedArgument = $next['text'] === ':' && in_array($previous['text'], ['(', ','], true);
            $classContext = in_array($previous['id'], [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF, T_ATTRIBUTE, T_USE], true)
                || $next['id'] === T_DOUBLE_COLON || $next['id'] === T_VARIABLE
                || in_array($previous['text'], [':', '?', '|', '&'], true)
                || in_array($next['text'], ['|', '&'], true);
            $first = strtolower(explode('\\', $t['text'])[0]);
            $knownAlias = isset($aliases[$first]);
            $builtin = in_array(strtolower($t['text']), ['array', 'bool', 'callable', 'false', 'float', 'int', 'iterable', 'mixed', 'never', 'null', 'object', 'self', 'static', 'string', 'true', 'void', 'parent'], true);
            if (! $builtin && ! $methodName && ! $namedArgument && ($t['id'] !== T_STRING || $classContext || ($knownAlias && $next['text'] !== '('))) {
                $kind = match (true) {
                    $next['id'] === T_DOUBLE_COLON && strtolower($tokens[$i + 2]['text'] ?? '') === 'class' => 'class_constant',
                    $next['id'] === T_DOUBLE_COLON => 'static_access',
                    $previous['id'] === T_NEW => 'new',
                    $previous['id'] === T_ATTRIBUTE => 'attribute',
                    $previous['id'] === T_USE => 'trait_use',
                    in_array($previous['id'], [T_EXTENDS, T_IMPLEMENTS], true) => 'inheritance',
                    default => 'type_or_name',
                };
                $out['references'][] = ['name' => $resolve($t['text']), 'kind' => $kind, 'line' => $t['line'], 'member' => $next['id'] === T_DOUBLE_COLON ? ($tokens[$i + 2]['text'] ?? null) : null];
                if ($next['id'] === T_VARIABLE) {
                    $out['typed_symbols'][] = ['variable' => $next['text'], 'name' => $resolve($t['text']), 'line' => $t['line']];
                }
            }
        }
        if (($t['id'] === T_STRING || $t['id'] === T_VARIABLE) && $next['text'] === '(' && $previous['id'] !== T_FUNCTION && $previous['id'] !== T_NEW) {
            $balance = 0;
            $end = $i + 1;
            for ($j = $i + 1; $j < $count; $j++) {
                if ($tokens[$j]['text'] === '(') { $balance++; }
                if ($tokens[$j]['text'] === ')' && --$balance === 0) { $end = $j; break; }
                if ($tokens[$j]['text'] !== ')') { /* balance only changes on parens */ }
            }
            $start = $i;
            if (in_array($previous['id'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $nest = 0;
                for ($j = $i - 1; $j >= 0; $j--) {
                    $s = $tokens[$j]['text'];
                    if (in_array($s, [')', ']'], true)) { $nest++; }
                    if (in_array($s, ['(', '['], true)) { if ($nest === 0) { break; } $nest--; }
                    if ($nest === 0 && in_array($s, [';', '{', '}', '=', ',', '=>', 'return'], true)) { break; }
                    $start = $j;
                }
            }
            $out['calls'][] = ['name' => $t['text'], 'line' => $t['line'], 'end_line' => $tokens[$end]['line'], 'receiver' => implode('', array_column(array_slice($tokens, $start, $i - $start), 'text')), 'arguments' => implode(' ', array_column(array_slice($tokens, $i + 2, max(0, $end - $i - 2)), 'text')), 'expression' => implode(' ', array_column(array_slice($tokens, $start, $end - $start + 1), 'text'))];
        }
    }
    return $out;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $root = realpath(__DIR__.'/../..');
    $paths = array_slice($argv, 1);
    if ($paths === ['--stdin-paths']) { $paths = preg_split('/\R/', trim(stream_get_contents(STDIN))) ?: []; }
    $files = [];
    foreach ($paths as $path) {
        $real = realpath($path);
        if ($real === false || ! str_starts_with($real, $root.'/') || preg_match('~(?:^|/)Insiders(?:/|$)~i', $path) || is_link($path)) {
            fwrite(STDERR, "Rejected source path: {$path}\n"); exit(2);
        }
        $files[] = scanPhp(substr($real, strlen($root) + 1), file_get_contents($real));
    }
    echo json_encode(['schema_version' => 1, 'method' => 'token_get_all; no application execution', 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}
