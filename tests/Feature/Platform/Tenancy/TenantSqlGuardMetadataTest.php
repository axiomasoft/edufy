<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\TenantContext;
use Platform\Infrastructure\Audit\AuditRepository;
use Platform\Infrastructure\StateMachine\NamedStateMachine;
use Platform\Infrastructure\Tenancy\TenantSchoolColumnMetadataCache;
use Platform\Infrastructure\Tenancy\TenantSqlWriteOwnerRegistry;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

function countSchemaColumnProbes(callable $operation): int
{
    $probes = 0;
    DB::listen(function ($query) use (&$probes): void {
        if (str_contains($query->sql, 'pg_attribute') || str_contains($query->sql, 'information_schema.columns')) {
            $probes++;
        }
    });

    $operation();

    return $probes;
}

it('does not repeat pg_catalog lookups for three users reads after warmup', function (): void {
    User::factory()->create();
    User::query()->count();

    $probes = countSchemaColumnProbes(function (): void {
        User::query()->count();
        User::query()->count();
        User::query()->count();
    });

    expect($probes)->toBe(0);
});

it('invalidates metadata cache after DDL on the same connection', function (): void {
    $cache = app(TenantSchoolColumnMetadataCache::class);
    $connection = DB::connection();
    $cache->hasSchoolColumn(connection: $connection, table: 'users');

    DB::statement('COMMENT ON TABLE users IS \'p16.14 metadata\'');

    try {
        $probes = countSchemaColumnProbes(function () use ($cache, $connection): void {
            $cache->hasSchoolColumn(connection: $connection, table: 'users');
        });
        expect($probes)->toBeGreaterThanOrEqual(1);
    } finally {
        DB::statement('COMMENT ON TABLE users IS NULL');
    }
});

it('keeps metadata cache memory bounded', function (): void {
    $cache = app(TenantSchoolColumnMetadataCache::class);
    $connection = DB::connection();

    for ($index = 0; $index < TenantSchoolColumnMetadataCache::LIMIT + 5; $index++) {
        $cache->hasSchoolColumn(connection: $connection, table: 'p1614_absent_'.$index);
    }

    expect($cache->count())->toBe(TenantSchoolColumnMetadataCache::LIMIT);
});

it('fails closed when the connection has no schema search_path', function (): void {
    $cache = app(TenantSchoolColumnMetadataCache::class);
    $connection = DB::connection();
    $property = new ReflectionProperty($connection, 'config');
    $original = $property->getValue($connection);
    $config = $original;
    $config['search_path'] = '';
    $property->setValue($connection, $config);

    try {
        expect(fn () => $cache->hasSchoolColumn(connection: $connection, table: 'users'))
            ->toThrow(LogicException::class, 'Кэш metadata SQL требует явный search_path.');
    } finally {
        $property->setValue($connection, $original);
    }
});

it('caches school_id metadata across repeated scoped reads on the same table', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $tenant = app(TenantContext::class);

    $tenant->runForSchool(schoolId: $school->id, operation: function () use ($school, $student): void {
        SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id]);
    });

    $probes = countSchemaColumnProbes(function () use ($tenant, $school): void {
        $tenant->runForSchool(schoolId: $school->id, operation: function (): void {
            SchoolEnrollment::query()->count();
            SchoolEnrollment::query()->count();
            SchoolEnrollment::query()->count();
        });
    });

    expect($probes)->toBeLessThanOrEqual(2);
});

it('invalidates metadata cache after explicit table forget (DDL surrogate)', function (): void {
    $cache = app(TenantSchoolColumnMetadataCache::class);
    $connection = DB::connection();
    $table = 'idt_school_enrollments';

    $cache->hasSchoolColumn(connection: $connection, table: $table);
    $cache->forgetTable(connectionName: $connection->getName(), table: $table);

    $probes = countSchemaColumnProbes(function () use ($cache, $connection, $table): void {
        $cache->hasSchoolColumn(connection: $connection, table: $table);
    });

    expect($probes)->toBeGreaterThanOrEqual(1);
});

it('does not leak school permissions when worker context switches A then B then cleared', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();
    $student = User::factory()->create();
    $tenant = app(TenantContext::class);

    $tenant->runForSchool(schoolId: $schoolA->id, operation: function () use ($schoolA, $student): void {
        SchoolEnrollment::factory()->create(['school_id' => $schoolA->id, 'student_id' => $student->id]);
        expect(SchoolEnrollment::query()->count())->toBe(1);
    });

    $tenant->runForSchool(schoolId: $schoolB->id, operation: function (): void {
        expect(SchoolEnrollment::query()->count())->toBe(0);
    });

    expect(fn () => $tenant->runForSchool(schoolId: $schoolA->id, operation: function (): void {
        throw new RuntimeException('worker failed');
    }))->toThrow(RuntimeException::class);

    $tenant->clear();

    expect(fn (): ?string => $tenant->schoolId())->toThrow(LogicException::class);
});

it('still denies raw school table access outside eloquent and registered owners', function (): void {
    $school = School::factory()->create();
    $tenant = app(TenantContext::class);

    $tenant->runForSchool(schoolId: $school->id, operation: function () use ($school): void {
        expect(fn () => DB::table('idt_school_enrollments')->where('school_id', $school->id)->count())
            ->toThrow(LogicException::class, 'Raw-доступ к школьному носителю вне allowlist запрещён.');
    });
});

it('registers platform write owners for audit and state machine seams', function (): void {
    $registry = app(TenantSqlWriteOwnerRegistry::class);

    expect($registry->allowsFrame(AuditRepository::class, 'write'))->toBeTrue()
        ->and($registry->allowsFrame(NamedStateMachine::class, 'writeStatus'))->toBeTrue()
        ->and($registry->allowsFrame(NamedStateMachine::class, 'writeState'))->toBeTrue()
        ->and($registry->allowsFrame('Some\\Other', 'write'))->toBeFalse();
});
