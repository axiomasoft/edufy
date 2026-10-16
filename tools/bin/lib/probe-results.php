<?php

declare(strict_types=1);

namespace EdufyTools\Probe;

use RuntimeException;

/** Actual per-file JUnit counts emitted by the canonical local service runner. */
function runnerFiles(string $root, string $service, string $output): array
{
    preg_match_all('#^test: result (storage/hybrid/local/l[a-f0-9]{10}/[A-Za-z0-9_]+[.]json)$#m', $output, $matches);
    if ($matches[1] === []) {
        throw new RuntimeException('probe: no canonical JUnit summary; headers or source declarations cannot prove runner counts');
    }
    $files = [];
    foreach (array_unique($matches[1]) as $relative) {
        $path = $root.'/'.$relative;
        if (! is_file($path)) {
            throw new RuntimeException('probe: missing runner summary '.$relative);
        }
        $summary = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (($summary['kind'] ?? null) !== 'module' || ($summary['service'] ?? null) !== $service || ($summary['suite'] ?? null) !== 'integration') {
            throw new RuntimeException('probe: invalid runner summary '.$relative);
        }
        // A deferred/skeleton companion module contributes no runner facts. It must never invalidate
        // another module's actual execution or supply a moved row of its own.
        $status = $summary['status'] ?? null;
        $emptyExit = match ($status) {
            'no-tests' => 3,
            'skeleton' => 0,
            default => null,
        };
        if ($emptyExit !== null && ($summary['exit'] ?? null) === $emptyExit && ($summary['tests'] ?? null) === 0
            && ($summary['files'] ?? []) === []
            && ($summary['passed'] ?? 0) === 0 && ($summary['failed'] ?? 0) === 0
            && ($summary['errors'] ?? 0) === 0 && ($summary['skipped'] ?? 0) === 0) {
            continue;
        }
        if (! is_array($summary['files'] ?? null) || $emptyExit !== null) {
            throw new RuntimeException('probe: invalid runner summary '.$relative);
        }
        foreach ($summary['files'] as $file => $counts) {
            if (! is_string($file) || ! str_starts_with($file, 'modules/'.$service.'/') || ! is_array($counts)) {
                throw new RuntimeException('probe: unexpected file in runner summary '.$relative);
            }
            foreach (['passed', 'failed', 'errors', 'skipped'] as $kind) {
                if (! isset($counts[$kind]) || ! is_int($counts[$kind]) || $counts[$kind] < 0) {
                    throw new RuntimeException('probe: invalid actual counts for '.$file);
                }
            }
            if (isset($files[$file])) {
                throw new RuntimeException('probe: duplicate runner facts for '.$file);
            }
            $files[$file] = array_intersect_key($counts, array_flip(['passed', 'failed', 'errors', 'skipped']));
        }
    }

    return $files;
}

function green(array $counts): bool
{
    return $counts['passed'] > 0 && $counts['failed'] === 0 && $counts['errors'] === 0 && $counts['skipped'] === 0;
}

/** Replace only requested top-level object sections, including the final section, preserving all outside bytes. */
function ledgerSections(array $data, array $sections, string $text): string
{
    foreach (array_unique($sections) as $key) {
        $head = "\n  ".json_encode($key).': ';
        if (substr_count($text, $head) !== 1) {
            throw new RuntimeException('probe: expected one top-level ledger section '.$key);
        }
        $start = strpos($text, $head) + strlen($head);
        $depth = 0;
        $quoted = false;
        $escaped = false;
        $end = null;
        for ($position = $start, $length = strlen($text); $position < $length; $position++) {
            $character = $text[$position];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $quoted = false;
                }

                continue;
            }
            if ($character === '"') {
                $quoted = true;
            } elseif ($character === '{' || $character === '[') {
                $depth++;
            } elseif ($character === '}' || $character === ']') {
                if (--$depth === 0) {
                    $end = $position + 1;
                    break;
                }
            }
        }
        if ($end === null) {
            throw new RuntimeException('probe: unterminated ledger section '.$key);
        }
        $body = json_encode($data[$key], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $body = preg_replace_callback('/^( +)/m', fn (array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $body);
        $text = substr($text, 0, $start).str_replace("\n", "\n  ", $body).substr($text, $end);
    }
    if (json_decode($text, true, flags: JSON_THROW_ON_ERROR) !== $data) {
        throw new RuntimeException('probe: ledger rewrite changed unexpected data');
    }

    return $text;
}
