<?php

declare(strict_types=1);

/*
 * C4.2 (owner decision 2026-10-15): a consumer port that still throws CapabilityUnavailable(..., 'pending:<X>') where
 * <X> is a closed iteration (status.json iterations.<X>.status done, or its slice done) outlived its iteration.
 * Existing cases are frozen in architecture/ledger/closed-iteration-debt.json (op => iteration) and may only shrink:
 * a new case fails, and so does a debt entry that no longer matches the code (re-point or remove it).
 * Runs inside `contracts check` and, because closing an iteration is a plans-only change, in the gate docs fast path.
 */
const CLOSED_REFS_STATUS = 'plans/2026.10.08-№2-EDUFY-HYBRID/status.json';
const CLOSED_REFS_DEBT = 'architecture/ledger/closed-iteration-debt.json';

/** @return list<string> errors */
function closedIterationRefErrors(string $root): array
{
    $statusFile = $root.'/'.CLOSED_REFS_STATUS;
    $debtFile = $root.'/'.CLOSED_REFS_DEBT;
    if (! is_file($statusFile) || ! is_file($debtFile)) {
        return ['closed-refs: missing '.(is_file($statusFile) ? CLOSED_REFS_DEBT : CLOSED_REFS_STATUS)];
    }
    $status = json_decode((string) file_get_contents($statusFile), true, flags: JSON_THROW_ON_ERROR);
    $debt = json_decode((string) file_get_contents($debtFile), true, flags: JSON_THROW_ON_ERROR)['ops'] ?? [];
    $closed = static function (string $iteration) use ($status): bool {
        $own = $status['iterations'][$iteration]['status'] ?? null;
        if ($own !== null) {
            return $own === 'done';
        }

        return in_array($status['slices'][substr($iteration, 0, 2)] ?? null, ['done', 'done_owner_go'], true);
    };

    $errors = [];
    $found = [];
    foreach (glob($root.'/modules/*/*/src/Infrastructure/Unavailable/*.php') ?: [] as $file) {
        preg_match_all("/new CapabilityUnavailable\\('([^']+)', '[a-z_]+', 'pending:([A-D]\\d\\.\\d)'\\)/", (string) file_get_contents($file), $m, PREG_SET_ORDER);
        foreach ($m as [, $op, $iteration]) {
            if (! $closed($iteration)) {
                continue;
            }
            $found[$op] = $iteration;
            if (($debt[$op] ?? null) !== $iteration) {
                $errors[] = "closed-refs: {$op} is unavailable as pending:{$iteration}, but {$iteration} is closed (".substr($file, strlen($root) + 1).'): re-point it to the open iteration that wires it';
            }
        }
    }
    foreach ($debt as $op => $iteration) {
        if (($found[$op] ?? null) !== $iteration) {
            $errors[] = "closed-refs: debt entry {$op} => {$iteration} no longer matches the code; remove it from ".CLOSED_REFS_DEBT;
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
