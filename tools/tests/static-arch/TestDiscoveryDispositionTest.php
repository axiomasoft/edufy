<?php

declare(strict_types=1);

use function EdufyTools\decodeLegacyTestLedger;
use function EdufyTools\decodeTestLedger;
use function EdufyTools\partitionModuleTests;

require_once dirname(__DIR__, 2).'/bin/lib/test-ledger.php';

/** Small input-contract fixture; no runtime or product acceptance is inferred from its recorded counts. */
function dispositionFixture(array $rows = []): array
{
    return ['schema_version' => 2, 'active' => [
        'schema_version' => '1',
        'obligations' => ['example.owner-acceptance' => ['deferral_allowed' => true]],
        'files' => array_map(static fn (array $row): array => $row + [
            'runner_results' => [], 'dependency_scan_exempt' => false, 'original_sha256' => null,
        ], $rows),
        'dependency_scan_exempt_files' => [],
    ]];
}

it('executes current tests and reports historical sources separately from deferred work', function (): void {
    $files = ['NativeTest.php', 'NewTest.php', 'OldTest.php', 'RetiredTest.php', 'PendingTest.php', 'BlockedTest.php'];
    $ledger = [
        'NativeTest.php' => ['status' => 'moved'],
        'NewTest.php' => ['status' => 'moved'],
        'OldTest.php' => ['status' => 'replaced_by:NativeTest.php'],
        'RetiredTest.php' => ['status' => 'obsolete:ADR-006'],
        'PendingTest.php' => ['status' => 'pending:example.owner-acceptance'],
        'BlockedTest.php' => ['status' => 'blocked'],
    ];
    expect(partitionModuleTests($files, $ledger))->toBe([
        'files' => ['NativeTest.php', 'NewTest.php'],
        'deferred' => ['PendingTest.php' => 'pending:example.owner-acceptance', 'BlockedTest.php' => 'blocked'],
        'excluded' => ['OldTest.php' => 'replaced_by:NativeTest.php', 'RetiredTest.php' => 'obsolete:ADR-006'],
    ]);
    // An explicit current disposition selects the executable replacement.
    expect(partitionModuleTests(['OldTest.php'], ['OldTest.php' => ['status' => 'moved']])['files'])->toBe(['OldTest.php']);
});

it('fails closed on unregistered and nonexecutable discovered dispositions', function (): void {
    foreach ([[], ['UnregisteredTest.php' => ['status' => 'removed']], ['UnregisteredTest.php' => ['status' => 'passed']]] as $ledger) {
        $refused = false;
        try {
            partitionModuleTests(['UnregisteredTest.php'], $ledger);
        } catch (RuntimeException $error) {
            $refused = str_contains($error->getMessage(), 'no ledger status') || str_contains($error->getMessage(), 'unknown status');
        }
        expect($refused)->toBe(true);
    }
});

it('requires an active snapshot and explicit registered deferral permission', function (): void {
    $valid = dispositionFixture([['file' => 'PendingTest.php', 'status' => 'pending:example.owner-acceptance']]);
    $cases = [
        ['active test dispositions missing', static function (array &$ledger): void {
            unset($ledger['active']);
        }],
        ['expected schema_version 2', static function (array &$ledger): void {
            $ledger['schema_version'] = 1;
        }],
        ['duplicate test disposition', static function (array &$ledger): void {
            $ledger['active']['files'][] = $ledger['active']['files'][0];
        }],
        ['unknown obligation', static function (array &$ledger): void {
            $ledger['active']['files'][0]['status'] = 'pending:unknown.owner-acceptance';
        }],
        ['pending on closed obligation', static function (array &$ledger): void {
            $ledger['active']['obligations']['example.owner-acceptance']['deferral_allowed'] = false;
        }],
        ['invalid obligation', static function (array &$ledger): void {
            unset($ledger['active']['obligations']['example.owner-acceptance']['deferral_allowed']);
        }],
        ['requires a target or requirement', static function (array &$ledger): void {
            $ledger['active']['files'][0]['status'] = 'replaced_by: ';
        }],
        ['requires a target or requirement', static function (array &$ledger): void {
            $ledger['active']['files'][0]['status'] = 'obsolete: ';
        }],
        ['invalid test disposition facts', static function (array &$ledger): void {
            $ledger['active']['files'][0]['runner_results'] = 'PASS';
        }],
        ['invalid test disposition facts', static function (array &$ledger): void {
            $ledger['active']['files'][0]['original_sha256'] = 'not-a-hash';
        }],
        ['inconsistent dependency exemption', static function (array &$ledger): void {
            $ledger['active']['files'][0]['dependency_scan_exempt'] = true;
        }],
        ['invalid dependency exemption', static function (array &$ledger): void {
            $ledger['active']['dependency_scan_exempt_files'][] = 'UnknownTest.php';
        }],
    ];
    foreach ($cases as [$message, $mutate]) {
        $ledger = $valid;
        $mutate($ledger);
        $refused = false;
        try {
            decodeTestLedger($ledger, ['PendingTest.php']);
        } catch (RuntimeException $error) {
            $refused = str_contains($error->getMessage(), $message);
        }
        expect($refused)->toBe(true);
    }
});

it('ignores contradictory history and normalizes current input order', function (): void {
    $ledger = dispositionFixture([
        ['file' => 'PendingTest.php', 'status' => 'pending:example.owner-acceptance'],
        ['file' => 'NativeTest.php', 'status' => 'moved'],
    ]);
    $expected = decodeTestLedger($ledger);
    $ledger['history'] = ['files' => [['file' => 'PendingTest.php', 'status' => 'moved'], ['file' => 'NativeTest.php', 'status' => 'pending:unknown']]];
    expect(decodeTestLedger($ledger))->toBe($expected);
    $ledger['active']['files'] = array_reverse($ledger['active']['files']);
    expect(decodeTestLedger(array_reverse($ledger, true)))->toBe($expected);
});

it('retains absent pending accounting without permitting a discovered expired deferral', function (): void {
    $ledger = dispositionFixture([['file' => 'AbsentTest.php', 'status' => 'pending:example.owner-acceptance']]);
    $ledger['active']['obligations']['example.owner-acceptance']['deferral_allowed'] = false;
    expect(decodeTestLedger($ledger)['files']['AbsentTest.php']['status'])->toBe('pending:example.owner-acceptance');
    $refused = false;
    try {
        decodeTestLedger($ledger, ['AbsentTest.php']);
    } catch (RuntimeException $error) {
        $refused = str_contains($error->getMessage(), 'pending on closed obligation');
    }
    expect($refused)->toBe(true);
});

it('keeps dependency exemptions independent of current pending status', function (): void {
    $ledger = dispositionFixture([['file' => 'NativeTest.php', 'status' => 'moved', 'dependency_scan_exempt' => true]]);
    $ledger['active']['dependency_scan_exempt_files'] = ['NativeTest.php'];
    $ledger['history'] = ['files' => [['file' => 'OtherTest.php', 'status' => 'pending:example.owner-acceptance']]];
    expect(decodeTestLedger($ledger)['dependency_scan_exempt_files'])->toBe(['NativeTest.php']);
});

it('decodes historical ordering only through the explicit migration fixture decoder', function (): void {
    $legacy = ['schema_version' => 1,
        'before' => ['files' => [['file' => 'OldTest.php', 'target' => 'NativeTest.php', 'status' => 'pending:example.owner-acceptance']]],
        'after' => ['new_or_changed' => [['file' => 'NativeTest.php', 'status' => 'moved']]],
    ];
    $current = dispositionFixture([['file' => 'NativeTest.php', 'status' => 'moved']]);
    $old = decodeLegacyTestLedger($legacy);
    expect(array_keys($old))->toBe(array_keys(decodeTestLedger($current)['files']))
        ->and($old['NativeTest.php']['status'])->toBe(decodeTestLedger($current)['files']['NativeTest.php']['status']);
    $refused = false;
    try {
        decodeTestLedger($legacy);
    } catch (RuntimeException $error) {
        $refused = str_contains($error->getMessage(), 'expected schema_version 2');
    }
    expect($refused)->toBe(true);
});

it('refuses an empty historical target instead of silently excluding its assertions', function (): void {
    foreach (['replaced_by:', 'obsolete: '] as $status) {
        $refused = false;
        try {
            partitionModuleTests(['OldTest.php'], ['OldTest.php' => ['status' => $status]]);
        } catch (RuntimeException $error) {
            $refused = str_contains($error->getMessage(), 'requires a target or requirement');
        }
        expect($refused)->toBe(true);
    }
});
