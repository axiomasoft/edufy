<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Historical/corrected/corrupt rows only in a guarded disposable test database. */
final class EnrollmentFixture
{
    public static function run(callable $operation): mixed
    {
        if (! app()->environment('testing') || getenv('APP_ENV') !== 'testing'
            || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            throw new LogicException('Enrollment fixture requires an isolated test database.');
        }

        return $operation();
    }
}
