<?php

declare(strict_types=1);

namespace EdufyTools;

/** Regex escapes belong to schema regex keywords, never to wire values or PHP type metadata. */
function contractSchemaHasBackslashes(mixed $schema): bool
{
    if (! is_array($schema)) {
        return str_contains((string) json_encode($schema), '\\\\');
    }
    $maps = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];
    $lists = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];
    $single = ['items', 'additionalItems', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems',
        'contains', 'propertyNames', 'not', 'if', 'then', 'else', 'contentSchema'];
    foreach ($schema as $keyword => $value) {
        if (str_contains((string) $keyword, '\\')) {
            return true;
        }
        if ($keyword === 'pattern' && is_string($value)) {
            continue;
        }
        if (in_array($keyword, $maps, true) && is_array($value)) {
            foreach ($value as $name => $child) {
                if (($keyword !== 'patternProperties' && str_contains((string) $name, '\\')) || contractSchemaHasBackslashes($child)) {
                    return true;
                }
            }
        } elseif (in_array($keyword, $lists, true) && is_array($value)) {
            foreach ($value as $child) {
                if (contractSchemaHasBackslashes($child)) {
                    return true;
                }
            }
        } elseif (in_array($keyword, $single, true)) {
            if (contractSchemaHasBackslashes($value)) {
                return true;
            }
        } elseif (str_contains((string) json_encode($value), '\\\\')) {
            return true;
        }
    }

    return false;
}

/** Only schemas reachable from an operation count as used; dependencies receive the same metadata checks. */
function contractOwnerSchemaFiles(string $contracts, string $owner, array $roots, callable $err): array
{
    $base = 'https://contracts.edufy.internal/'.$owner.'/http/v1/';
    $queue = $roots;
    $files = [];
    for ($i = 0; $i < count($queue); $i++) {
        $file = $queue[$i];
        if (isset($files[$file])) {
            continue;
        }
        $files[$file] = true;
        $path = $contracts.'/'.$owner.'/http/v1/'.$file;
        if (! is_file($path)) {
            $err("{$owner}: missing referenced schema {$file}");

            continue;
        }
        $schema = readJson($path);
        ($schema['$id'] ?? null) === $base.$file || $err("{$file}: \$id mismatch");
        ($schema['$schema'] ?? null) === 'https://json-schema.org/draft/2020-12/schema' || $err("{$file}: not draft 2020-12");
        contractSchemaHasBackslashes($schema) && $err("{$file}: PHP class names / backslashes are not allowed in wire schemas");
        $visit = static function (mixed $value) use (&$visit, &$queue, $base): void {
            if (! is_array($value)) {
                return;
            }
            $ref = $value['$ref'] ?? null;
            if (is_string($ref)) {
                $ref = explode('#', $ref, 2)[0];
                $local = str_starts_with($ref, $base) ? substr($ref, strlen($base)) : $ref;
                // Neither foreign owners nor arbitrary paths can account for an owner's schema.
                if (preg_match('/^[a-z0-9][a-z0-9_.-]*\.schema\.json$/D', $local) === 1) {
                    $queue[] = $local;
                }
            }
            foreach (['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas',
                'allOf', 'anyOf', 'oneOf', 'prefixItems'] as $keyword) {
                foreach ($value[$keyword] ?? [] as $child) {
                    $visit($child);
                }
            }
            foreach (['items', 'additionalItems', 'additionalProperties', 'unevaluatedProperties', 'unevaluatedItems',
                'contains', 'propertyNames', 'not', 'if', 'then', 'else', 'contentSchema'] as $keyword) {
                $visit($value[$keyword] ?? null);
            }
        };
        $visit($schema);
    }

    return $files;
}

/**
 * Inspect the operation argument of call(), not authorization context or payload strings.
 * Indirect operation expressions retain the conservative file-wide literal scan (constants, variables, wrappers).
 *
 * @return list<string>
 */
function contractClientOperations(string $source, array $services): array
{
    $tokens = array_values(array_filter(token_get_all($source), static fn ($t): bool => ! is_array($t)
        || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $pattern = '/^(?:'.implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $services)).')\.[a-z0-9_]+\.[a-z0-9_]+$/D';
    $literal = static function (mixed $token) use ($pattern): ?string {
        if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }
        $value = substr($token[1], 1, -1);

        return preg_match($pattern, $value) === 1 ? $value : null;
    };
    $all = array_values(array_unique(array_filter(array_map($literal, $tokens))));
    $operations = [];
    $calls = 0;
    foreach ($tokens as $i => $token) {
        if (! is_array($token) || ! in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            || ($tokens[$i + 1][0] ?? null) !== T_STRING || strtolower($tokens[$i + 1][1]) !== 'call'
            || ($tokens[$i + 2] ?? null) !== '(') {
            continue;
        }
        $calls++;
        $operation = $literal($tokens[$i + 3] ?? null);
        if ($operation !== null && ($tokens[$i + 4] ?? null) === ',') {
            $operations[] = $operation;
        } else {
            array_push($operations, ...$all);
        }
    }

    return $calls === 0 ? $all : array_values(array_unique($operations));
}
