<?php

declare(strict_types=1);

require_once __DIR__.'/../bin/lib/probe-results.php';
require_once __DIR__.'/../bin/test';

use const EdufyTools\Probe\VALID_BINDING_MODES;

use function EdufyTools\childEnv;
use function EdufyTools\deriveBindingEvidence;
use function EdufyTools\Probe\acceptanceProbeRevision;
use function EdufyTools\Probe\bindingGitOutput;
use function EdufyTools\Probe\bindingModeSatisfies;
use function EdufyTools\Probe\validateBindingEvidence;
use function EdufyTools\Probe\verifyAcceptanceReceipt;

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

function rejected(callable $operation, string $diagnostic): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), $diagnostic), 'Unexpected refusal: '.$error->getMessage());

        return;
    }
    throw new RuntimeException("Expected refusal: {$diagnostic}");
}

$inventory = json_decode(file_get_contents(__DIR__.'/release-acceptance.json'), true, flags: JSON_THROW_ON_ERROR);
$enrollment = null;
$contours = [];
foreach ($inventory['contours'] as $contour) {
    $contours[] = $contour['contour'];
    foreach ($contour['scenarios'] as $scenario) {
        check(in_array($scenario['required_binding_mode'], VALID_BINDING_MODES, true), 'Inventory has an unclassified scenario');
        check($scenario['selector'] !== 'dev-contour:enrollment', 'Enrollment requires Docker Compose on the host');
    }
}
foreach ($inventory['host_contours'] as $contour) {
    foreach ($contour['scenarios'] as $scenario) {
        check(in_array($scenario['required_binding_mode'] ?? null, VALID_BINDING_MODES, true), 'Host inventory has an unclassified scenario');
        if ($contour['contour'] === '01' && $scenario['selector'] === 'dev-contour:enrollment') {
            $enrollment = $scenario;
        }
    }
}
$edge = 'public->school:school.enrollment.activate';
check($contours === ['01', '02', '03', '04', '05', '06', '07', '08'], 'Acceptance contours 01–08 are required');
check(($enrollment['required_binding_mode'] ?? null) === 'mixed' && ($enrollment['required_live_edges'] ?? null) === [$edge],
    'Enrollment must prove its required live edge');

$matrix = [
    'live' => ['live', 'mixed', 'double'],
    'mixed' => ['mixed', 'double'],
    'double' => ['double'],
    'unavailable' => ['unavailable'],
];
foreach ($matrix as $mode => $requirements) {
    foreach ([...VALID_BINDING_MODES, 'hybrid'] as $requirement) {
        check(bindingModeSatisfies($mode, $requirement) === in_array($requirement, $requirements, true), "Invalid sufficiency result for {$mode}/{$requirement}");
    }
}

$revision = str_repeat('a', 40);
$receipt = [
    'status' => 'passed', 'tests' => 1, 'passed' => 1, 'failed' => 0, 'errors' => 0, 'skipped' => 0,
    'binding_mode' => 'live', 'synthetic_edges' => [],
    'receipt_binding' => ['git_commit' => $revision, 'input_digest_sha256' => str_repeat('b', 64),
        'junit_sha256' => str_repeat('c', 64)],
];
$mixed = array_replace($receipt, ['binding_mode' => 'mixed', 'synthetic_edges' => ['identity-fixture']]);
$missingMode = $receipt;
unset($missingMode['binding_mode']);
foreach ([
    [$missingMode, 'missing or invalid binding_mode'],
    [array_replace($receipt, ['binding_mode' => 'hybrid']), 'missing or invalid binding_mode'],
    [array_replace($receipt, ['synthetic_edges' => ['fake_drivers:AICORE_LLM_DRIVER']]), 'invalid synthetic_edges'],
    [array_replace($receipt, ['binding_mode' => 'mixed']), 'invalid synthetic_edges'],
    [array_replace($receipt, ['synthetic_edges' => [false]]), 'synthetic_edges must be a list'],
    [array_replace($receipt, ['skipped' => 1]), 'expected passed status and zero'],
    [array_replace($receipt, ['failed' => 1]), 'expected passed status and zero'],
    [array_replace($receipt, ['errors' => 1]), 'expected passed status and zero'],
    [array_replace($receipt, ['status' => 'failed']), 'expected passed status and zero'],
    [array_replace($receipt, ['tests' => 0]), 'expected positive tests count'],
    [array_replace($receipt, ['passed' => 0]), 'expected positive passed count'],
    [array_replace($receipt, ['receipt_binding' => null]), 'missing or invalid receipt_binding'],
    [array_replace_recursive($receipt, ['receipt_binding' => ['input_digest_sha256' => 'bad']]), 'input_digest_sha256'],
    [array_replace_recursive($receipt, ['receipt_binding' => ['junit_sha256' => 'bad']]), 'junit_sha256'],
    [array_replace_recursive($receipt, ['receipt_binding' => ['git_commit' => str_repeat('d', 40)]]), 'must match the expected revision'],
] as [$invalid, $message]) {
    rejected(fn () => validateBindingEvidence($invalid, expectedRevision: $revision), $message);
}
rejected(fn () => validateBindingEvidence($receipt, 'unavailable'), 'does not satisfy');
rejected(fn () => validateBindingEvidence(array_replace($mixed, ['binding_mode' => 'double']), 'live'), 'does not satisfy');
rejected(fn () => validateBindingEvidence($mixed, 'mixed', [$edge]), 'required live edges');
rejected(fn () => validateBindingEvidence(array_replace($mixed, ['live_edges' => [$edge], 'synthetic_edges' => [$edge]]), 'mixed', [$edge]), 'claims them as synthetic');
$mixed['live_edges'] = [$edge];
check(validateBindingEvidence($mixed, 'mixed', [$edge], $revision)['git_commit'] === $revision, 'Mixed receipt and revision must verify');

$single = ['contours' => [['contour' => '01', 'scenarios' => [$enrollment]]]];
$verdict = ['contour' => '01', 'scenario' => $enrollment['scenario'], 'receipt' => $mixed + ['command' => $enrollment['command']]];
$summary = ['completed' => true, 'failed' => 0, 'exit_code' => 0, 'head_sha' => $revision, 'scenarios' => [$verdict]];
check(verifyAcceptanceReceipt($summary, $single, $revision) === ['scenarios_verified' => 1, 'binding_modes' => ['mixed' => 1]],
    'Embedded acceptance receipt must verify');
rejected(fn () => verifyAcceptanceReceipt(array_replace($summary, ['scenarios' => [$verdict, $verdict]]), $single, $revision), 'duplicate');
rejected(fn () => verifyAcceptanceReceipt(array_replace($summary, ['scenarios' => [array_replace($verdict, ['scenario' => 'different'])]]), $single, $revision), 'missing receipt');
rejected(fn () => verifyAcceptanceReceipt(array_replace($summary, ['git_commit' => str_repeat('d', 40)]), $single, $revision), 'revision differs');

$scenarios = array_slice($inventory['contours'][0]['scenarios'], 0, 2);
$pair = ['contours' => [['contour' => '01', 'scenarios' => $scenarios]]];
$linked = $summary;
$linked['scenarios'] = [];
$receiptsByPath = [];
foreach ($scenarios as $index => $scenario) {
    $path = 'scenarios/scenario-'.($index + 1).'/receipt.json';
    $linked['scenarios'][] = ['contour' => '01', 'scenario' => $scenario['scenario'],
        'selector' => $scenario['selector'], 'command' => $scenario['command'], 'receipt_file' => $path];
    $receiptsByPath[$path] = $receipt + ['command' => $scenario['command']];
}
// Resolve links as release-admit does before verifying the acceptance run.
$loadLinked = static function (array $summary) use ($receiptsByPath): array {
    foreach ($summary['scenarios'] as &$verdict) {
        $verdict['receipt'] = $receiptsByPath[$verdict['receipt_file']];
    }

    return $summary;
};
check(verifyAcceptanceReceipt($loadLinked($linked), $pair, $revision)['scenarios_verified'] === 2, 'Matching receipt links must verify');
$withHost = $pair + ['host_contours' => $single['contours']];
$combined = $loadLinked($linked);
rejected(fn () => verifyAcceptanceReceipt($combined, $withHost, $revision), 'missing receipt for 01 '.$enrollment['scenario']);
$combined['scenarios'][] = $verdict;
check(verifyAcceptanceReceipt($combined, $withHost, $revision) === ['scenarios_verified' => 3, 'binding_modes' => ['live' => 2, 'mixed' => 1]],
    'Receipts for both regular and host scenarios must verify');
$combined['scenarios'][2]['receipt']['binding_mode'] = 'double';
rejected(fn () => verifyAcceptanceReceipt($combined, $withHost, $revision), 'does not satisfy required_binding_mode=mixed');
[$linked['scenarios'][0]['receipt_file'], $linked['scenarios'][1]['receipt_file']] =
    [$linked['scenarios'][1]['receipt_file'], $linked['scenarios'][0]['receipt_file']];
rejected(fn () => verifyAcceptanceReceipt($loadLinked($linked), $pair, $revision), 'scenario receipt command mismatch');
$repeated = $loadLinked($linked);
$pair['contours'][0]['scenarios'][1]['command'] = $scenarios[0]['command'];
foreach ($repeated['scenarios'] as $index => &$verdict) {
    $verdict['command'] = $verdict['receipt']['command'] = $scenarios[0]['command'];
    $verdict['stdout_file'] = 'scenarios/scenario-'.($index + 1).'/stdout.log';
}
unset($verdict);
rejected(fn () => verifyAcceptanceReceipt($repeated, $pair, $revision), 'scenario receipt is outside its verdict directory');

$run = sys_get_temp_dir().'/edufy-binding-evidence-'.bin2hex(random_bytes(8));
$marker = $run.'/harness/binding-evidence.json';
mkdir($run.'/harness', 0700, true);
try {
    $savedRevision = getenv('EDUFY_GIT_REVISION');
    $savedCommit = getenv('GIT_COMMIT');
    file_put_contents($run.'/.git', 'gitdir: '.$run."/missing-host-worktree\n");
    try {
        $ciCommit = str_repeat('b', 40);
        putenv('GIT_COMMIT='.$ciCommit);
        putenv('EDUFY_GIT_REVISION='.strtoupper($revision));
        $root = dirname(__DIR__, 2);
        $head = bindingGitOutput($root, 'rev-parse', '--verify', 'HEAD');
        check($head !== null && acceptanceProbeRevision($root) === $head, 'Git HEAD must take precedence over both environment revisions');
        check(acceptanceProbeRevision($run) === $revision, 'Project revision must take precedence without Git metadata');
        putenv('EDUFY_GIT_REVISION=invalid');
        check(acceptanceProbeRevision($run) === $ciCommit, 'A valid CI commit must survive an invalid project revision');
        putenv('GIT_COMMIT=abcd123');
        rejected(fn () => acceptanceProbeRevision($run), 'acceptance probe needs a Git revision');
    } finally {
        putenv($savedRevision === false ? 'EDUFY_GIT_REVISION' : 'EDUFY_GIT_REVISION='.$savedRevision);
        putenv($savedCommit === false ? 'GIT_COMMIT' : 'GIT_COMMIT='.$savedCommit);
        unlink($run.'/.git');
    }
    $inputs = ['kind' => 'module', 'target' => 'Journal', 'suite' => 'unit'];
    $env = childEnv([]);
    $double = deriveBindingEvidence($inputs, $env, ['identity'], null, $run);
    check($double['binding_mode'] === 'double' && $double['synthetic_edges'][0] === 'no_database'
        && str_starts_with($double['synthetic_edges'][1], 'fake_drivers:MESSENGER_DRIVER')
        && $double['synthetic_edges'][2] === 'owner_boundary_fixtures:identity', 'Runner must report the actual synthetic edges');
    $changed = deriveBindingEvidence($inputs + ['filter' => 'SomeTest'], $env, ['identity'], null, $run);
    check($double['receipt_binding']['input_digest_sha256'] !== $changed['receipt_binding']['input_digest_sha256'], 'Filter must change the input digest');
    file_put_contents($marker, '{"binding_mode":"live"}');
    rejected(fn () => deriveBindingEvidence($inputs, $env, ['identity'], null, $run), 'cannot claim binding_mode=live');
    rejected(fn () => deriveBindingEvidence(['kind' => 'service', 'suite' => 'component'], [], ['identity'], null, $run), 'cannot claim binding_mode=live');
    file_put_contents($marker, '{"binding_mode":"unavailable"}');
    $unavailable = deriveBindingEvidence($inputs, $env, [], null, $run);
    check($unavailable['binding_mode'] === 'unavailable' && in_array('unavailable_ports', $unavailable['synthetic_edges'], true),
        'The in-run marker must classify intentional unavailable ports');
} finally {
    if (is_file($marker)) {
        unlink($marker);
    }
    rmdir($run.'/harness');
    rmdir($run);
}

echo "binding-evidence: inventory, sufficiency matrix, strict receipt admission and runtime derivation passed\n";
