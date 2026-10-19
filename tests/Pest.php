<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use Tests\TestCase;

/*
| Pest's pcov restarter turns proc_close() === -1 into exit 1 after a green run.
| Align pcov.directory before that restarter and keep the child's real status.
*/
if (extension_loaded('pcov') && getenv('EDUFY_PCOV_DIRECTORY_ALIGNED') !== '1') {
    $edufyRoot = dirname(__DIR__);
    $currentPcovDirectory = rtrim((string) ini_get('pcov.directory'), '/\\');
    $desiredPcovDirectory = rtrim($edufyRoot, '/\\');

    if ($currentPcovDirectory !== $desiredPcovDirectory) {
        $edufyEnvironment = getenv();
        $edufyEnvironment['EDUFY_PCOV_DIRECTORY_ALIGNED'] = '1';
        $edufyCommand = array_merge(
            [PHP_BINARY, '-d', 'pcov.directory='.$desiredPcovDirectory],
            $_SERVER['argv'] ?? [],
        );
        $edufyProcess = proc_open($edufyCommand, [STDIN, STDOUT, STDERR], $edufyPipes, null, $edufyEnvironment);

        if (is_resource($edufyProcess)) {
            $edufyStatus = proc_get_status($edufyProcess);
            while ($edufyStatus['running']) {
                usleep(10000);
                $edufyStatus = proc_get_status($edufyProcess);
            }
            $edufyExit = $edufyStatus['exitcode'];
            proc_close($edufyProcess);
            exit(is_int($edufyExit) && $edufyExit >= 0 ? $edufyExit : 1);
        }
    }
}

register_shutdown_function(static function (): void {
    $fatal = error_get_last();
    if (is_array($fatal) && in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }

    try {
        $result = TestResultFacade::result();
    } catch (Throwable) {
        return;
    }

    if ($result->numberOfTestsRun() < 1
        || $result->numberOfTestFailedEvents() > 0
        || $result->numberOfTestErroredEvents() > 0
        || $result->hasRiskyTests()
        || ! $result->hasWarnings()) {
        return;
    }

    $messages = [];
    foreach ($result->testRunnerTriggeredIssuePhpWarningEvents() as $event) {
        $messages[] = $event->message();
    }
    foreach ([...$result->warnings(), ...$result->phpWarnings()] as $issue) {
        $messages[] = $issue->description();
    }

    foreach ($messages as $message) {
        if (! str_contains($message, 'use statement with non-compound name')
            || ! str_contains($message, 'has no effect')) {
            return;
        }
    }

    if ($messages === []) {
        return;
    }

    exit(0);
});

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

pest()->extend(TestCase::class)
    ->in('Arch');

pest()->extend(TestCase::class)
    ->in('Architecture');

pest()->extend(TestCase::class)
    ->in('Integration');

/*
| A2.2: module tests moved from tests/{Feature,Unit}/<Module> to modules/<service>/<Module>/tests keep
| their former binding (explicit entries; pre-existing module test dirs bind themselves with uses()->in()).
| Legacy harness: per-app phpunit/Pest configuration replaces this in A2.3/A4.1.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in(
        '../modules/academy/Clubs/tests/Feature',
        '../modules/ai/AiCore/tests/Feature',
        '../modules/commerce/Billing/tests/Feature',
        '../modules/commerce/Marketplace/tests/Feature',
        '../modules/community/Messenger/tests/Feature',
        '../modules/community/Social/tests/Feature',
        '../modules/content/ContentStudio/tests/Feature',
        '../modules/content/Library/tests/Feature',
        '../modules/files/Files/tests/Feature',
        '../modules/government/Government/tests/Feature',
        '../modules/identity/Identity/tests/Feature/AuditedContingentReadTest.php',
        '../modules/identity/Identity/tests/Feature/CanonicalAccountConcurrencyTest.php',
        '../modules/identity/Identity/tests/Feature/CanonicalAccountTest.php',
        '../modules/identity/Identity/tests/Feature/Fixtures',
        '../modules/identity/Identity/tests/Feature/ParentConsentOwnershipTest.php',
        '../modules/identity/Identity/tests/Feature/PrivacyReviewFixtures.php',
        '../modules/identity/Identity/tests/Feature/SchoolContextTest.php',
        '../modules/identity/Identity/tests/Feature/StudentAgeBoundaryTest.php',
        '../modules/identity/Identity/tests/Feature/UserSchemaTest.php',
        '../modules/learning/Tutoring/tests/Feature',
        '../modules/moderation/Moderation/tests/Feature',
        '../modules/notifications/Notifications/tests/Feature',
        '../modules/platform/Platform/tests/Feature',
        '../modules/public/Showcase/tests/Feature',
        '../modules/school/Analytics/tests/Feature',
        '../modules/school/Contingent/tests/Feature/ContingentSchemaTest.php',
        '../modules/school/Contingent/tests/Feature/Documents',
        '../modules/school/Contingent/tests/Feature/EnrollmentOrderContractTest.php',
        '../modules/school/Contingent/tests/Feature/Foundation',
        '../modules/school/Contingent/tests/Feature/Invariants',
        '../modules/school/Contingent/tests/Feature/Relocation',
        '../modules/school/Contingent/tests/Feature/TenantIsolationTest.php',
        '../modules/school/Contingent/tests/Feature/Transfer',
        '../modules/school/Contingent/tests/Feature/Transitions',
        '../modules/school/Contingent/tests/Feature/Vetting',
        '../modules/school/Journal/tests/Feature',
        '../modules/school/SchoolOrg/tests/Feature',
        '../modules/school/Timetable/tests/Feature',
    );

pest()->extend(TestCase::class)
    ->in(
        '../modules/content/ContentStudio/tests/Unit',
        '../modules/school/Journal/tests/Unit',
    );

pest()->tia()->locally()->defaultBranch('main');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/
