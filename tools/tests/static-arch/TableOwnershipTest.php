<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/*
 * B1.1 (review-A-verdict §6.1–6.2, A5.2-7 moved here from D1.1): a module may name only its own service's tables. A table
 * of architecture/manifests/data-ownership.json whose owner_service is another service, found in a SQL string literal
 * or as the table argument of table()/from()/join*() or an Eloquent `$table` property of non-test module code, is a FAIL —
 * unless it is pinned in the shrink-only baseline below, which may contain only sites of ledger links with
 * kind=blocked, blocked_by=residual_foreign_sql (architecture/ledger/hybrid-progress.json runtime_links.a5_1).
 * Framework tables (owner_service "runtime": cache, jobs, migrations, owner-local outbox/inbox/audit) exist in every
 * schema and are never foreign. STATIC_ARCH_TABLE_OWNERSHIP_DUMP=<file> writes every finding (discovery aid).
 */

/** @return list<array{path: string, line: int, table: string, owner: string, service: string, via: string}> */
function edufy_table_ownership_findings(): array
{
    $ownership = json_decode(File::get(base_path('architecture/manifests/data-ownership.json')), true, 512, JSON_THROW_ON_ERROR);
    $owners = [];
    foreach ($ownership['objects'] as $o) {
        if (in_array($o['kind'], ['table', 'partition_family', 'absent_table_reference'], true) && is_string($o['owner_service'] ?? null)) {
            $name = $o['kind'] === 'partition_family' ? explode('_y', $o['name'])[0] : $o['name'];
            $owners[$name][$o['owner_service']] = true;
        }
    }
    // Framework tables live in every service schema: never foreign.
    $owners = array_filter($owners, static fn (array $s): bool => ! isset($s['runtime']));
    if (count($owners) < 100) {
        throw new RuntimeException('table-ownership: data-ownership.json yields only '.count($owners).' tables (a scan of nothing is not a pass)');
    }
    $names = array_keys($owners);
    usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    $alternation = implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names));
    // A SQL statement (not prose that happens to contain "from"): starts with a statement keyword, or SELECT … FROM,
    // or a validation rule exists:/unique:.
    $sqlWord = '/^\s*\(?\s*(select|insert|update|delete|with|truncate|lock|create|alter|drop|merge|copy)\b|\bselect\b[\s\S]*\bfrom\b|\b(exists|unique):[a-z_]+/i';
    $tableIn = '/(?<![A-Za-z0-9_.$>:-])"?('.$alternation.')"?(?![A-Za-z0-9_])/';
    $tableArg = ['table', 'from', 'join', 'leftjoin', 'rightjoin', 'crossjoin', 'joinwhere', 'leftjoinwhere', 'rightjoinwhere', 'joinlateral', 'leftjoinlateral', 'fromraw', 'insertusing',
        'hastable', 'hascolumn', 'hascolumns', 'getcolumnlisting', 'getcolumns', 'dropifexists', 'create'];

    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $findings = [];
    $add = static function (string $path, int $line, string $table, string $service, string $via) use (&$findings, $owners): void {
        if (! isset($owners[$table]) || isset($owners[$table][$service])) {
            return;
        }
        $findings[$path.':'.$line.':'.$table] = ['path' => $path, 'line' => $line, 'table' => $table, 'owner' => implode(',', array_keys($owners[$table])), 'service' => $service, 'via' => $via];
    };
    foreach (File::allFiles(base_path('modules')) as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || str_contains($path, '/tests/') || preg_match('#^modules/([a-z_]+)/[A-Za-z]+/#', $path, $m) !== 1) {
            continue;
        }
        $service = $m[1];
        $nodes = $parser->parse(File::get($file->getPathname())) ?? [];
        // 1. table()/from()/join*() with a literal table argument (alias and schema prefix stripped)
        foreach ($finder->find($nodes, static fn (Node $n): bool => ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\StaticCall)
            && $n->name instanceof Node\Identifier && in_array(strtolower($n->name->toString()), $tableArg, true)
            && $n->args !== [] && $n->args[0] instanceof Node\Arg && $n->args[0]->value instanceof Node\Scalar\String_) as $call) {
            $raw = strtolower(trim($call->args[0]->value->value));
            $table = preg_replace('/\s+as\s+.*$|\s+.*$/', '', $raw);
            $table = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
            $add($path, $call->getStartLine(), trim($table, '"'), $service, $call->name->toString().'()');
        }
        // 2. Eloquent `$table` property
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\Property::class) as $prop) {
            foreach ($prop->props as $p) {
                if ($p->name->toString() === 'table' && $p->default instanceof Node\Scalar\String_) {
                    $add($path, $p->getStartLine(), strtolower($p->default->value), $service, '$table');
                }
            }
        }
        // 3. SQL-looking string literals (plain, interpolated parts, heredoc/nowdoc)
        $strings = [];
        foreach ($finder->findInstanceOf($nodes, Node\Scalar\String_::class) as $s) {
            $strings[] = [$s->value, $s->getStartLine()];
        }
        foreach ($finder->findInstanceOf($nodes, Node\InterpolatedStringPart::class) as $s) {
            $strings[] = [$s->value, $s->getStartLine()];
        }
        foreach ($strings as [$value, $line]) {
            if (preg_match($sqlWord, $value) !== 1) {
                continue;
            }
            // single-quoted SQL literals are values, not relations
            $sql = preg_replace("/'(?:[^']|'')*'/", "''", strtolower($value)) ?? '';
            if (preg_match_all($tableIn, $sql, $hits) > 0) {
                foreach (array_unique($hits[1]) as $table) {
                    $add($path, $line, $table, $service, 'sql string');
                }
            }
        }
    }
    ksort($findings);

    return array_values($findings);
}

it('names only own-service tables in module SQL (TableOwnership, shrink-only baseline of ledger-blocked sites)', function (): void {
    $findings = edufy_table_ownership_findings();
    if (($dump = getenv('STATIC_ARCH_TABLE_OWNERSHIP_DUMP')) !== false && $dump !== '') {
        file_put_contents($dump, json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
    // Shrink-only baseline (B1.1, review-A-verdict §6.2): the 19 ledger links blocked by residual_foreign_sql → their
    // "path|table" pins. Owners remove a link's pins in the named iteration; a pin that no longer matches a finding
    // fails (delete it), a new link may never be added, a link must stay kind=blocked/residual_foreign_sql in the ledger.
    $baseline = [
        'data-25e3a6c4a166dadd' => ['modules/academy/Clubs/src/Domain/Detectors/MinorWithoutParentApprovalDetector.php|users'],   // B2.1
        'data-c6d51cd070978335' => ['modules/academy/Clubs/src/Domain/Detectors/MinorWithoutParentApprovalDetector.php|users'],   // B2.1
        'data-9e67690b8395dc91' => ['modules/academy/Clubs/src/Domain/Detectors/OrphanSchoolMembershipDetector.php|idt_school_enrollments'], // C1.1
        'data-5d7a3c03f12794ae' => ['modules/academy/Clubs/src/Domain/Detectors/SessionOnExcludedDayDetector.php|org_calendar_days'], // C1.1
        'data-cec1f171aafdf0c8' => ['modules/academy/Clubs/src/Domain/Detectors/SessionOnExcludedDayDetector.php|org_calendar_days'], // C1.1
        'data-2c9392e28ea35cfc' => ['modules/ai/AiCore/src/Application/Reconciliation/ReconcileCreditBijection.php|bil_credit_entries'], // C4.1
        'data-5d99681d20ef4358' => ['modules/ai/AiCore/src/Infrastructure/Billing/EloquentAiTaskCreditScan.php|bil_credit_entries'], // C4.1
        'data-6a61006aef7bd6e6' => ['modules/ai/AiCore/src/Infrastructure/Billing/EloquentAiTaskCreditScan.php|bil_credit_entries'], // C4.1
        'data-e8c498dd79460b53' => ['modules/ai/AiCore/src/Infrastructure/Billing/EloquentAiTaskCreditScan.php|bil_credit_entries'], // C4.1
        'data-6dc06472e235debb' => ['modules/ai/AiCore/src/Infrastructure/Detectors/WithdrawnSubjectActiveRunDetector.php|jrn_submissions'], // C1.1
        'data-a1e428eb1ee5cf84' => ['modules/ai/AiCore/src/Infrastructure/Detectors/WithdrawnSubjectActiveRunDetector.php|jrn_submissions'], // C1.1
        'data-d38f0916306f5945' => ['modules/ai/AiCore/src/Infrastructure/Detectors/WithdrawnSubjectActiveRunDetector.php|jrn_submissions'], // C1.1
        'data-102f4bb575a25a5d' => ['modules/commerce/Billing/src/Infrastructure/Detectors/OrphanConsumeEntryDetector.php|ai_tasks'], // C4.2
        'data-missing-learning-course' => ['modules/commerce/Marketplace/src/Domain/Market/Services/ListingPublicationGuard.php|crs_courses',
            'modules/commerce/Marketplace/src/Domain/Market/Services/ListingPublicationGuard.php|crs_steps'], // C3.2
        'data-e8eb4b5d47a255ff' => ['modules/school/Contingent/src/Infrastructure/Tenancy/ContingentTenantSqlExemption.php|idt_parent_links'], // B2.1
        'data-24fef94a2943c03a' => ['modules/school/Journal/src/Domain/Detectors/AiConfirmedMarkDetector.php|ai_tasks'], // C4.2
        'data-7a8d834732dd9b2a' => ['modules/school/Journal/src/Domain/Detectors/AiConfirmedMarkDetector.php|ai_tasks'], // C4.2
        'data-be4e9f27b30c30fb' => ['modules/school/Journal/src/Domain/Detectors/AiConfirmedMarkDetector.php|ai_tasks'], // C4.2
        'data-f7894f48ae02bb74' => ['modules/school/Journal/src/Domain/Detectors/AiConfirmedMarkDetector.php|ai_tasks'], // C4.2
    ];
    $problems = [];
    count($baseline) <= 19 || $problems[] = 'baseline grew beyond the 19 known links: '.count($baseline);
    $ledger = json_decode(File::get(base_path('architecture/ledger/hybrid-progress.json')), true, 512, JSON_THROW_ON_ERROR);
    $links = [];
    foreach ($ledger['runtime_links']['a5_1']['links'] as $l) {
        $links[$l['id']] = $l;
    }
    $pinned = [];
    foreach ($baseline as $id => $pins) {
        $l = $links[$id] ?? null;
        if ($l === null || ($l['kind'] ?? null) !== 'blocked' || ! in_array('residual_foreign_sql', $l['blocked_by'] ?? [], true)) {
            $problems[] = "{$id}: not a ledger link with kind=blocked, blocked_by=residual_foreign_sql";

            continue;
        }
        $sites = array_map(static fn (string $s): string => explode(':', $s)[0], $l['sites'] ?? []);
        foreach ($pins as $pin) {
            in_array(explode('|', $pin)[0], $sites, true) || $problems[] = "{$id}: pin {$pin} is not a site of the ledger link";
            $pinned[$pin] = true;
        }
    }
    $seen = [];
    foreach ($findings as $f) {
        $key = $f['path'].'|'.$f['table'];
        $seen[$key] = true;
        isset($pinned[$key]) || $problems[] = "{$f['path']}:{$f['line']}: {$f['service']} names {$f['table']} of {$f['owner']} ({$f['via']})";
    }
    foreach (array_keys($pinned) as $pin) {
        isset($seen[$pin]) || $problems[] = "stale baseline pin {$pin}: remove it (shrink-only)";
    }
    expect($problems)->toBe([]);
});
