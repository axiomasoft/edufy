<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Исторические и намеренно нарушенные данные ТОЛЬКО для DDL/изоляционных тестов. */
final class EnrollmentFixture
{
    public static function run(callable $operation): mixed
    {
        if (app()->environment() !== 'testing' || getenv('APP_ENV') !== 'testing'
            || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            throw new LogicException('Enrollment fixtures требуют изолированную testing DB.');
        }

        return $operation();
    }
}
