<?php

declare(strict_types=1);

/*
 * Pending consumer capabilities name their own permanent operation obligation. Required pending operations may
 * retain only the exact frozen debt; resolving a capability requires removing its exception. This tooling
 * obligation never grants runtime availability, and validation uses no scheduling or plan inputs.
 */
const CLOSED_REFS_DEBT = 'architecture/ledger/closed-iteration-debt.json';
// SHA-256 of the sorted, newline-separated original operation identities; changing the registry cannot grow it.
const CLOSED_REFS_BASELINE_SHA256 = 'b0db42dc25f089c2b77e0c59c3218dd137252c61671b7ba09ba7af9686f01191';

/** @return list<string> errors */
function closedIterationRefErrors(string $root): array
{
    $debtFile = $root.'/'.CLOSED_REFS_DEBT;
    if (! is_file($debtFile)) {
        return ['closed-refs: missing '.CLOSED_REFS_DEBT];
    }
    $raw = (string) file_get_contents($debtFile);
    try {
        $registry = json_decode($raw, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return ['closed-refs: invalid debt registry JSON'];
    }

    // json_decode keeps only the last duplicate key. Refuse ambiguous identities and fields before using them.
    preg_match_all('/"(?:\\\\.|[^"\\\\])*"|[{}\\[\\]:,]/s', $raw, $tokens);
    $stack = [];
    foreach ($tokens[0] as $i => $token) {
        if ($token === '{' || $token === '[') {
            $stack[] = [];
        } elseif ($token === '}' || $token === ']') {
            array_pop($stack);
        } elseif (str_starts_with($token, '"') && ($tokens[0][$i + 1] ?? null) === ':') {
            $key = json_decode($token, flags: JSON_THROW_ON_ERROR);
            $level = count($stack) - 1;
            if (isset($stack[$level][$key])) {
                return ['closed-refs: invalid duplicate registry key '.$key];
            }
            $stack[$level][$key] = true;
        }
    }

    if (! $registry instanceof stdClass || ($registry->schema_version ?? null) !== '2'
        || ! is_string($registry->rule ?? null)
        || ! ($registry->obligations ?? null) instanceof stdClass
        || ! ($registry->ops ?? null) instanceof stdClass
        || ! is_array($registry->baseline_ops ?? null)) {
        return ['closed-refs: invalid debt registry schema'];
    }
    $baseline = $registry->baseline_ops;
    if (array_filter($baseline, static fn ($op): bool => ! is_string($op)) !== []) {
        return ['closed-refs: invalid frozen debt baseline'];
    }
    if (hash('sha256', implode("\n", $baseline)) !== CLOSED_REFS_BASELINE_SHA256) {
        return ['closed-refs: invalid operation outside frozen debt baseline'];
    }
    $obligations = (array) $registry->obligations;
    $debt = (array) $registry->ops;
    $errors = [];
    foreach ($obligations as $op => $obligation) {
        if (! $obligation instanceof stdClass
            || array_diff(array_keys((array) $obligation), ['consumer', 'owner', 'required']) !== []
            || ! is_bool($obligation->required ?? null)
            || ! is_string($obligation->consumer ?? null) || ! is_string($obligation->owner ?? null)
            || preg_match('/^[a-z_]+\.[a-z_]+\.[a-zA-Z0-9_.]+$/D', $op) !== 1
            || explode('.', $op)[0] !== $obligation->consumer
            || ! is_file($root.'/apps/'.$obligation->consumer.'/service.json')
            || ! is_file($root.'/apps/'.$obligation->owner.'/service.json')
            || (in_array($op, $baseline, true) && ! $obligation->required)) {
            $errors[] = 'closed-refs: invalid obligation '.$op;
        }
    }
    foreach ($debt as $op => $entry) {
        if (! isset($obligations[$op]) || ! ($obligations[$op]->required ?? false)) {
            $errors[] = "closed-refs: debt entry {$op} no longer matches required pending code";
        }
        if (! in_array($op, $baseline, true)) {
            $errors[] = 'closed-refs: '.$op.' outside frozen debt baseline';
        }
        if (! $entry instanceof stdClass || array_keys((array) $entry) !== ['obligation']
            || ($entry->obligation ?? null) !== $op) {
            $errors[] = 'closed-refs: invalid debt obligation '.$op;
        }
    }
    if ($errors !== []) {
        return $errors;
    }

    $found = [];
    foreach (glob($root.'/modules/*/*/src/Infrastructure/Unavailable/*.php') ?: [] as $file) {
        preg_match_all("/new CapabilityUnavailable\\('([^']+)', '([^']+)', '([^']*)'\\)/", (string) file_get_contents($file), $matches, PREG_SET_ORDER);
        foreach ($matches as [, $op, $owner, $reason]) {
            if (! str_starts_with($reason, 'pending:') && ! isset($obligations[$op])) {
                continue;
            }
            $source = substr($file, strlen($root) + 1);
            $obligation = $obligations[$op] ?? null;
            if ($reason !== 'pending:'.$op) {
                $errors[] = "closed-refs: {$op} pending obligation does not match operation ({$source})";

                continue;
            }
            if ($obligation === null || $obligation->owner !== $owner
                || $obligation->consumer !== explode('/', $source)[1]) {
                $errors[] = "closed-refs: invalid or missing obligation {$op} owner/consumer ({$source})";

                continue;
            }
            if ($obligation->required) {
                $found[$op] = true;
                if (($debt[$op]->obligation ?? null) !== $op) {
                    $errors[] = "closed-refs: {$op} is unavailable for required obligation ({$source}); resolve the capability or retain only frozen debt";
                }
            }
        }
    }
    foreach ($debt as $op => $entry) {
        if (! isset($found[$op])) {
            $errors[] = "closed-refs: debt entry {$op} no longer matches required pending code; remove it from ".CLOSED_REFS_DEBT;
        }
    }

    return $errors;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $errors = closedIterationRefErrors(dirname(__DIR__, 3));
    foreach ($errors as $e) {
        fwrite(STDERR, $e."\n");
    }
    echo 'closed-refs: '.($errors === [] ? 'PASS' : count($errors).' error(s)')."\n";
    exit($errors === [] ? 0 : 1);
}
