<?php

declare(strict_types=1);

use Contingent\Contracts\ClassGroupMembershipProcess;
use Identity\Contracts\SchoolContextResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'edufy_test' || getenv('FILESYSTEM_DISK') !== 'testing') {
    throw new LogicException('Unsafe class group membership worker environment');
}

require dirname(__DIR__, 4).'/vendor/autoload.php';

$app = require dirname(__DIR__, 4).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$role = $argv[2];

if ($app->environment() !== 'testing' || DB::selectOne('SELECT current_database() AS name')->name !== 'edufy_test' || config('filesystems.default') !== 'testing') {
    throw new LogicException('Unsafe class group membership worker environment');
}

DB::select("SELECT set_config('application_name', ?, false)", ['edufy-class-group-'.$role]);
$assign = fn (string $groupId): string => app(SchoolContextResolver::class)->runForSchool(userId: $input['actor_id'], schoolId: $input['school_id'], operation: fn () => app(ClassGroupMembershipProcess::class)->assign(['group_id' => $groupId, 'student_id' => $input['student_id'], 'joined_at' => '2026-09-01'], $input['actor_id']));

try {
    if ($role === 'first') {
        DB::transaction(function () use ($assign, $input): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [implode(':', [$input['school_id'], $input['class_id'], $input['student_id'], 'language'])]);
            touch($input['barrier'].'.ready');
            $deadline = microtime(true) + 15;
            while (! is_file($input['barrier'].'.release')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Class group membership release barrier timeout');
                }

                usleep(20_000);
            }

            $assign($input['first_group_id']);
        });
    } else {
        $assign($input['second_group_id']);
    }

    echo json_encode(['result' => 'assigned'], JSON_THROW_ON_ERROR);
} catch (LogicException) {
    echo json_encode(['result' => 'rejected'], JSON_THROW_ON_ERROR);
}
