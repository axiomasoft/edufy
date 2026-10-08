<?php

declare(strict_types=1);

use Tests\Support\TestResourceGuard;

require dirname(__DIR__, 2).'/tests/Support/TestResourceGuard.php';

putenv('TEST_RUN_ID=a1_guard_fixture');
$valid = (object) [
    'current_role' => 'edufy_fixture', 'session_role' => 'edufy_fixture',
    'can_login' => true, 'database_owner' => 'edufy_fixture',
    'ownership_marker' => 'edufy-test-run:a1_guard_fixture',
];
TestResourceGuard::assertDatabaseIdentity($valid, 'edufy_fixture');
$cases = [
    'set-role' => ['current_role', 'other'],
    'other-session' => ['session_role', 'other'],
    'non-login' => ['can_login', false],
    'other-owner' => ['database_owner', 'other'],
    'missing-marker' => ['ownership_marker', null],
    'other-run-marker' => ['ownership_marker', 'edufy-test-run:other'],
];
foreach ($cases as $name => [$field, $value]) {
    $actual = clone $valid;
    $actual->{$field} = $value;
    try {
        TestResourceGuard::assertDatabaseIdentity($actual, 'edufy_fixture');
    } catch (RuntimeException $exception) {
        echo $name.': REJECTED'.PHP_EOL;
        continue;
    }
    throw new RuntimeException($name.': guard accepted unsafe resource identity');
}
try {
    TestResourceGuard::assertDatabaseIdentity($valid, '');
} catch (RuntimeException $exception) {
    echo 'empty-config-login: REJECTED'.PHP_EOL;
    exit(0);
}
throw new RuntimeException('guard accepted an empty configured LOGIN');
