<?php

declare(strict_types=1);

use const EdufyTools\AST_FACT_SECTIONS;

use function EdufyTools\astFactsFreshness;
use function EdufyTools\astFactsManifest;
use function EdufyTools\finalizeAstFacts;

require_once dirname(__DIR__).'/bin/lib/ast-facts.php';

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
    echo "OK {$message}\n";
}

$root = dirname(__DIR__, 2);
$out = $root.'/storage/hybrid/modernization/T14';
$probe = static function (string $service, string $run) use ($root, $out): array {
    $file = $out.'/'.$run.'.json';
    // Separate work directories also exercise cold export: no shared result cache or staging file.
    $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/bin/isolation').' '.$service
        .' --out='.escapeshellarg($out.'/reports/'.$run).' --emit-ast-facts='.escapeshellarg($file);
    passthru($cmd, $code);
    check($code === 0, "{$run} isolation");
    $facts = astFactsManifest($file);
    check($facts['schema_version'] === 'edufy.ast-facts.v1' && $facts['service'] === $service
        && $facts['coverage']['status'] === 'complete' && $facts['coverage']['phpstan_exit'] === 0 && $facts['coverage']['general_errors'] === [], "{$run} complete coverage");
    foreach ([...array_map(static fn ($key) => $facts[$key], AST_FACT_SECTIONS), $facts['coverage']['gaps']] as $rows) {
        foreach ($rows as $row) {
            if (! preg_match('~^(modules|apps)/'.preg_quote($service, '~').'/~', $row['file']) || ! is_file($root.'/'.$row['file'])) {
                throw new RuntimeException('Invalid fact location '.json_encode($row));
            }
        }
    }
    array_walk_recursive($facts, static function ($value): void {
        if (is_string($value) && (str_starts_with($value, '/') || str_contains($value, '/vendor/edufy/'))) {
            throw new RuntimeException('Leaked host or mirror path '.$value);
        }
    });

    return $facts;
};

$ai = $probe('ai', 'ai-run1');
$decision = array_column($ai['wire_handlers'], null, 'operation_id')['ai.runs.decide'];
$handlers = 'AiCore\\Presentation\\Internal\\RunsHandlers';
check($decision['resolution'] === 'resolved', 'ai.runs.decide resolved');
foreach (['handler' => 'decide', 'authorizer' => 'authorizeDecide', 'revalidator' => 'revalidateDecide'] as $slot => $method) {
    check($decision['slots'][$slot] === [['class' => $handlers, 'method' => $method, 'wrapped_in' => $slot === 'handler' ? ['DB::transaction'] : []]], "{$slot} resolves to {$handlers}::{$method}");
}
$bindings = array_column(array_filter($ai['container_bindings'], static fn ($row) => $row['provider_method'] === 'registerUnavailableAdapters'), null, 'abstract');
foreach (['Identity\\ConsentService', 'School\\SchoolMembershipReader', 'Identity\\StudentAgeReader'] as $port) {
    $row = $bindings['AiCore\\Application\\Ports\\'.$port];
    check($row['binding_kind'] === 'conditional_live_or_unavailable' && count($row['live_concretes']) === 1 && count($row['unavailable_concretes']) === 1, $port.' conditional binding');
}
check($bindings['AiCore\\Application\\Ports\\Platform\\RetentionHoldFacts']['binding_kind'] === 'unavailable_only', 'RetentionHoldFacts unavailable-only binding');
check((bool) array_filter($ai['table_accesses'], static fn ($r) => $r['symbol'] === 'AiCore\\Domain\\Models\\AiTask' && $r['table'] === 'ai_tasks'), 'AiTask model table');
check((bool) array_filter($ai['coverage']['gaps'], static fn ($r) => $r['reason'] === 'unresolved table in table()'), 'dynamic table recorded in coverage gaps');
check((bool) array_filter($ai['call_edges'], static fn ($r) => $r['commit_boundary'] && str_ends_with($r['to'], 'DB::transaction')), 'transaction boundary');
check((bool) array_filter($ai['call_edges'], static fn ($r) => $r['from'] === 'session.start' && str_ends_with($r['to'], 'StartSession::createFromTransition')), 'FSM creation action');
check((bool) array_filter($ai['call_edges'], static fn ($r) => $r['from'] === 'task.start' && str_ends_with($r['to'], 'AiTaskRunWriter::transitionAction')), 'FSM action from a shared closure factory');
foreach (['owner_require', 'unavailable_throw'] as $kind) {
    check((bool) array_filter($ai['capability_uses'], static fn ($r) => $r['kind'] === $kind && is_string($r['capability_id'])), $kind.' capability IDs');
}
$probe('ai', 'ai-run2');
$digest = hash_file('sha256', $out.'/ai-run1.json');
check(hash_file('sha256', $out.'/ai-run2.json') === $digest, 'byte-identical AI runs, SHA-256 '.$digest);
$student = $probe('student', 'student');
check(in_array('apps/student/src/Workspace/Core/AssistedProcessController.php', array_column($student['call_edges'], 'file'), true), 'Student BFF controller call edges');
$admin = $probe('admin', 'admin');
check($admin['kind'] === 'bff' && $admin['coverage']['scanned_php_files'] >= 1, 'admin BFF scanned');
check(in_array('apps/admin/src/Providers/AdminBffServiceProvider.php', array_column($admin['container_bindings'], 'file'), true), 'Admin BFF provider container bindings');

$staging = astFactsManifest($out.'/reports/ai-run1/ai/ast-facts.staging.json');
$meta = array_intersect_key($ai, array_flip(['service', 'kind', 'modules', 'analyzer', 'fingerprints'])) + $ai['coverage'];
$dest = $out.'/publication-test.json';
foreach (['nonzero exit' => ['phpstan_exit' => 1], 'general error' => ['general_errors' => ['synthetic PHPStan error']],
    'unknown class' => ['unknown_class_refs' => 1], 'missing staging' => []] as $label => $error) {
    $data = $label === 'missing staging' ? [] : $staging;
    file_put_contents($dest, 'previous artifact');
    $rejected = finalizeAstFacts($data, $error + $meta, $dest);
    check($rejected['coverage']['status'] === 'partial' && file_get_contents($dest) === 'previous artifact', $label.' preserves destination');
    finalizeAstFacts($data, $error + $meta, $dest, true);
    check(astFactsManifest($dest)['coverage']['status'] === 'partial', $label.' explicitly published as partial');
}

// Independent reference for the source fingerprint, including PHP outside the module's src directory.
$inputs = [];
foreach (['src', 'database/factories', 'database/seeders'] as $dir) {
    $base = $root.'/modules/ai/AiCore/'.$dir;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $inputs[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
}
ksort($inputs, SORT_STRING);
$hash = hash_init('sha256');
foreach ($inputs as $path => $digest) {
    hash_update($hash, $path."\0".$digest."\n");
}
check(hash_final($hash) === $ai['fingerprints']['sources_sha256'], 'source fingerprint matches independent file-by-file SHA-256');

// Each steady-state sample re-reads the source, config and lockfile bytes.
$times = [];
for ($i = 0; $i < 9; $i++) {
    $start = hrtime(true);
    $freshness = astFactsFreshness($root, 'ai', $out.'/ai-run1.json');
    $times[] = (hrtime(true) - $start) / 1e6;
    if (! $freshness['fresh']) {
        throw new RuntimeException('AI fingerprints are stale');
    }
}
printf("First AI freshness check %.3f ms\n", $times[0]);
sort($times);
check($times[4] < 15, sprintf('AI freshness median %.3f ms (9 samples)', $times[4]));

// A digest mismatch in any one of the three independent inputs must invalidate the document.
foreach ($ai['fingerprints'] as $key => $_) {
    $metadata = array_intersect_key($ai, array_flip(['schema_version', 'service', 'fingerprints']));
    $metadata['fingerprints'][$key] = str_repeat('0', 64);
    file_put_contents($out.'/stale.json', json_encode($metadata, JSON_THROW_ON_ERROR));
    check(astFactsFreshness($root, 'ai', $out.'/stale.json')['status'] === 'stale', "stale {$key} detected");
}
