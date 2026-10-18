#!/bin/bash
# Run the module tests of modules/<service>/* in the context of apps/<service> (legacy compatibility for the owner runner, which gives
# every app its own test layout). Generated config lives in storage/hybrid/module-tests/<service>/ (ignored):
# phpunit.xml (one suite per module), tests/Pest.php binding every module test to AppTestCase, which boots
# apps/<service>/bootstrap/app.php through Edufy\Testing\TestResourceGuard (run-owned PostgreSQL only).
# Needs: TEST_RUN_ID, a guarded database edufy_<TEST_RUN_ID>_test reachable as pgsql:5432 (docker compose
# -f docker/compose.tools.yaml --profile baseline), apps/<service>/vendor with dev dependencies.
# Usage (inside the tools container, cwd /app): [MODULE_TESTS_EXCLUDE=<list>] bash tools/tests/module-tests-in-app.sh <service> [pest args]
set -u
s=$1; shift
root=$(pwd)
[ -f "apps/$s/vendor/autoload.php" ] || { echo "apps/$s/vendor missing" >&2; exit 2; }
work="storage/hybrid/module-tests/$s"; rm -rf "$work"; mkdir -p "$work/tests" "$work/support"
rel="../../../../../modules/$s"
{
  echo '<?xml version="1.0" encoding="UTF-8"?>'
  echo "<phpunit bootstrap=\"$root/$work/tests/bootstrap.php\" colors=\"false\" cacheDirectory=\"$root/$work/.phpunit.cache\" failOnEmptyTestSuite=\"true\">"
  echo '  <testsuites>'
  for m in modules/$s/*/; do m=$(basename "$m"); [ -d "modules/$s/$m/tests" ] || continue
    echo "    <testsuite name=\"$m\"><directory suffix=\"Test.php\">$root/modules/$s/$m/tests</directory>"
    # Optional MODULE_TESTS_EXCLUDE: file listing repo-relative test files that cannot run in this app yet
    # (e.g. they reference another service's classes); they are reported, never counted as passing.
    if [ -n "${MODULE_TESTS_EXCLUDE:-}" ] && [ -f "$MODULE_TESTS_EXCLUDE" ]; then
      grep "^modules/$s/$m/tests/" "$MODULE_TESTS_EXCLUDE" | while read -r f; do echo "      <exclude>$root/$f</exclude>"; done
    fi
    echo "    </testsuite>"; done
  echo '  </testsuites>'
  echo '</phpunit>'
} > "$work/phpunit.xml"
cat > "$work/support/AppTestCase.php" <<PHP
<?php

declare(strict_types=1);

namespace EdufyModuleTests;

use Edufy\Testing\TestResourceGuard;
use Illuminate\Foundation\Testing\TestCase;

abstract class AppTestCase extends TestCase
{
    public function createApplication()
    {
        TestResourceGuard::configure('$root/apps/$s', ['MESSENGER_DRIVER' => 'fake', 'SOCIAL_DRIVER' => 'fake',
            'BILLING_PAYMENT_DRIVER' => 'fake', 'AICORE_LLM_DRIVER' => 'fake', 'AICORE_VOICE_DRIVER' => 'fake',
            // schema per service (tools/bin/db provisions it for real); extensions such as vector live in public.
            'DB_SCHEMA' => '$s,public']);
        \$app = require '$root/apps/$s/bootstrap/app.php';
        \$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        // Same run-owned disks as Edufy\\Testing\\ModuleTestCase::defineEnvironment (apps carry no config/ yet).
        \$storage = TestResourceGuard::storageRoot();
        \$app->useStoragePath(\$storage);
        \$app['config']->set('filesystems.default', 'testing');
        foreach (['testing' => 'app/testing', 'local' => 'app/private', 'public' => 'app/public'] as \$disk => \$path) {
            \$app['config']->set('filesystems.disks.'.\$disk, ['driver' => 'local', 'root' => \$storage.'/'.\$path, 'throw' => true]);
        }
        TestResourceGuard::assertSafe(\$app);

        return \$app;
    }
}

// Legacy class-based module tests still extend the root harness Tests\\TestCase (removed); in the app
// context it is this app-booting case. Rewriting them is test migration.
if (! class_exists('Tests\\TestCase', false)) {
    class_alias(AppTestCase::class, 'Tests\\TestCase');
}
PHP
cat > "$work/tests/bootstrap.php" <<PHP
<?php

require '$root/apps/$s/vendor/autoload.php';
require_once dirname(__DIR__).'/support/AppTestCase.php';
PHP
cat > "$work/tests/Pest.php" <<PHP
<?php

require_once dirname(__DIR__).'/support/AppTestCase.php';

pest()->extend(EdufyModuleTests\AppTestCase::class)->in('$rel');
PHP
cd "$work" && exec "$root/apps/$s/vendor/bin/pest" --test-directory="../../$work/tests" --configuration phpunit.xml --log-junit junit.xml "$@"
