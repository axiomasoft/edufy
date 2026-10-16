<?php

declare(strict_types=1);

use function EdufyTools\partitionModuleTests;

require_once dirname(__DIR__, 2).'/bin/lib/test-ledger.php';

it('executes current tests and reports historical sources separately from deferred work', function (): void {
    $files = ['NativeTest.php', 'NewTest.php', 'OldTest.php', 'RetiredTest.php', 'PendingTest.php', 'BlockedTest.php'];
    $ledger = [
        'NativeTest.php' => ['status' => 'moved'],
        'OldTest.php' => ['status' => 'replaced_by:NativeTest.php'],
        'RetiredTest.php' => ['status' => 'obsolete:ADR-006'],
        'PendingTest.php' => ['status' => 'pending:C4.2'],
        'BlockedTest.php' => ['status' => 'blocked'],
    ];
    expect(partitionModuleTests($files, $ledger))->toBe([
        'files' => ['NativeTest.php', 'NewTest.php'],
        'deferred' => ['PendingTest.php' => 'pending:C4.2', 'BlockedTest.php' => 'blocked'],
        'excluded' => ['OldTest.php' => 'replaced_by:NativeTest.php', 'RetiredTest.php' => 'obsolete:ADR-006'],
    ]);
    // The latest disposition changes selection; historical exclusion never overrides a new migration.
    expect(partitionModuleTests(['OldTest.php'], ['OldTest.php' => ['status' => 'moved']])['files'])->toBe(['OldTest.php']);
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
