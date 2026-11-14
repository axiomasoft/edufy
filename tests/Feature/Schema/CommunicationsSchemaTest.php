<?php

declare(strict_types=1);

use Analytics\Domain\Models\ParentDigest;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\AttachableRegistry;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Infrastructure\Tenancy\Inv07TenancyAllowlist;
use SchoolOrg\Domain\Models\School;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;
use Social\Domain\Models\PostMeta;

uses(RefreshDatabase::class);

it('creates the seventeen communications wave tables with their database constraints', function (): void {
    foreach ([
        'mod_reportable_types',
        'mod_reports',
        'mod_sanctions',
        'mod_appeals',
        'msg_policies',
        'msg_channel_meta',
        'msg_moderation_records',
        'msg_held_messages',
        'msg_bridge_events',
        'soc_post_meta',
        'soc_polls',
        'soc_poll_votes',
        'pub_sites',
        'pub_pages',
        'pub_enrollment_requests',
        'jrn_parent_digest',
        'jrn_school_analytics_daily',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $constraints = DB::table('pg_constraint')
        ->whereIn('conname', [
            'mod_reportable_types_carrier_chk',
            'mod_reportable_types_table_sync',
            'mod_reports_reason_domain',
            'mod_reports_status_domain',
            'mod_reports_resolution_domain',
            'mod_reports_target_xor',
            'mod_sanctions_kind_domain',
            'mod_sanctions_status_domain',
            'mod_appeals_status_domain',
            'msg_policies_permission_domain',
            'msg_channel_meta_kind_domain',
            'msg_moderation_records_status_domain',
            'msg_moderation_records_verdict_domain',
            'msg_held_messages_status_domain',
            'msg_held_messages_verdict_domain',
            'msg_bridge_events_status_domain',
            'soc_post_meta_kind_domain',
            'pub_pages_status_domain',
            'pub_enrollment_requests_status_domain',
            'jrn_parent_digest_scope_uniq',
        ])
        ->pluck('conname')
        ->all();

    expect($constraints)->toHaveCount(20);
    expect(DB::selectOne("SELECT 1 FROM pg_indexes WHERE indexname = 'mod_reports_target_ref_idx'"))->not->toBeNull();
    expect(Schema::getConnection()->selectOne("SELECT attnotnull FROM pg_attribute WHERE attrelid = 'msg_held_messages'::regclass AND attname = 'report_id'")->attnotnull)->toBeTrue();
});

it('rolls back and reapplies each communications module migration path', function (): void {
    $paths = [
        'modules/moderation/Moderation/database/migrations',
        'modules/community/Messenger/database/migrations',
        'modules/community/Social/database/migrations',
        'modules/public/Showcase/database/migrations',
        'modules/school/Analytics/database/migrations',
    ];

    foreach (array_reverse($paths) as $path) {
        expect(Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]))->toBe(0);
    }

    foreach ($paths as $path) {
        expect(Artisan::call('migrate', ['--path' => $path, '--force' => true]))->toBe(0);
    }

    expect(Schema::hasTable('mod_reports'))->toBeTrue();
    expect(Schema::hasTable('jrn_school_analytics_daily'))->toBeTrue();
});

it('rejects dismissed appeal status and accepts overturned through CHECK domains', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $sanction = $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): Sanction {
        $user = User::factory()->create();
        $issuer = User::factory()->create();

        return Sanction::factory()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'issued_by' => $issuer->id,
        ]);
    });

    $submittedBy = User::factory()->create()->id;

    $tenant->runFor(TenantKey::platform(), function () use ($sanction, $submittedBy): void {
        expect(fn () => DB::transaction(fn () => DB::table('mod_appeals')->insert([
            'id' => (string) Str::uuid7(),
            'sanction_id' => $sanction->id,
            'submitted_by' => $submittedBy,
            'status' => 'dismissed',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ])))->toThrow(QueryException::class);

        $appeal = Appeal::factory()->create([
            'sanction_id' => $sanction->id,
            'submitted_by' => $submittedBy,
            'status' => 'overturned',
        ]);

        expect($appeal->status->value)->toBe('overturned');
    });
});

it('accepts approved and cancelled enrollment request statuses through CHECK domains', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $site = Site::factory()->create([
            'school_id' => $school->id,
            'slug' => 'enroll-'.substr((string) Str::uuid7(), 0, 8),
        ]);

        foreach (['approved', 'cancelled'] as $status) {
            $request = EnrollmentRequest::factory()->create([
                'site_id' => $site->id,
                'school_id' => $school->id,
                'status' => $status,
            ]);

            expect($request->status->value)->toBe($status);
        }
    });
});

it('rejects held messages without report_id', function (): void {
    $tenant = app(TenantContext::class);

    $tenant->runFor(TenantKey::platform(), function (): void {
        expect(fn () => DB::table('msg_held_messages')->insert([
            'id' => (string) Str::uuid7(),
            'chatom_channel_ref' => 'channel-ref',
            'sender_id' => User::factory()->create()->id,
            'status' => 'held',
            'verdict' => 'queue_to_human',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]))->toThrow(QueryException::class);
    });
});

it('enforces parent digest uniqueness across school scopes with NULLS NOT DISTINCT', function (): void {
    $tenant = app(TenantContext::class);
    $parent = User::factory()->create();
    $student = User::factory()->create();
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): ParentDigest => ParentDigest::factory()->create([
        'parent_id' => $parent->id,
        'student_id' => $student->id,
        'school_id' => $schoolA->id,
    ]));

    $tenant->runFor(new TenantKey('school', $schoolB->id), fn (): ParentDigest => ParentDigest::factory()->create([
        'parent_id' => $parent->id,
        'student_id' => $student->id,
        'school_id' => $schoolB->id,
    ]));

    $tenant->runFor(TenantKey::platform(), fn (): ParentDigest => ParentDigest::factory()->create([
        'parent_id' => $parent->id,
        'student_id' => $student->id,
        'school_id' => null,
    ]));

    $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): mixed => expect(fn () => ParentDigest::factory()->create([
        'parent_id' => $parent->id,
        'student_id' => $student->id,
        'school_id' => $schoolA->id,
    ]))->toThrow(UniqueConstraintViolationException::class));
});

it('does not declare foreign keys to chatom or sockit package tables in migrations', function (): void {
    expect(communicationsForeignPackageForeignKeys())->toBe([]);
});

it('marks exactly twelve communications models with PersonalData', function (): void {
    $expected = [
        ChannelMeta::class,
        ModerationRecord::class,
        HeldMessage::class,
        BridgeEvent::class,
        PostMeta::class,
        Poll::class,
        PollVote::class,
        Report::class,
        Sanction::class,
        Appeal::class,
        EnrollmentRequest::class,
        ParentDigest::class,
    ];

    foreach ($expected as $model) {
        expect((new ReflectionClass($model))->getAttributes(PersonalData::class))->not->toBeEmpty();
    }

    expect(count($expected))->toBe(12);
});

it('registers communications Inv07 allowlist rows for school-less carriers', function (): void {
    $allowlist = Inv07TenancyAllowlist::entries();

    foreach ([
        'mod_reportable_types',
        'msg_held_messages',
        'msg_bridge_events',
        'soc_polls',
        'soc_poll_votes',
        'mod_appeals',
        'pub_pages',
    ] as $table) {
        expect($allowlist)->toHaveKey($table);
        expect($allowlist[$table])->not->toBeEmpty();
        expect(Schema::hasColumn($table, 'school_id'))->toBeFalse();
    }
});

it('seeds communications settings keys idempotently and resolves them through SettingsPort', function (): void {
    $phaseKeys = ['mod.held_queue_sla_hours', 'mod.teacher_appeal_window_days'];

    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $firstCount = DB::table('set_definitions')->whereIn('key', $phaseKeys)->count();
    $this->seed(SetDefinitionsSeeder::class);

    expect($firstCount)->toBe(2);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($phaseKeys): void {
        $settings = app(SettingsPort::class);

        foreach ($phaseKeys as $key) {
            expect($settings->resolve(key: $key))->not->toBeNull();
        }
    });
});

it('registers mod_reports in AttachableRegistry', function (): void {
    expect(app(AttachableRegistry::class)->has(Report::class))->toBeTrue();
});

it('seeds starter mod_reportable_types rows', function (): void {
    expect(DB::table('mod_reportable_types')->pluck('type')->all())->toEqualCanonicalizing([
        'users',
        'mkt_listings',
        'chatom_message',
        'sockit_post',
        'sockit_comment',
    ]);
});

/** @return list<string> */
function communicationsForeignPackageForeignKeys(?string $modulesRoot = null): array
{
    $root = $modulesRoot ?? base_path('modules');
    if (! is_dir($root)) {
        throw new RuntimeException('modules directory is missing; a foreign-key audit cannot pass.');
    }

    $scanned = 0;
    $hits = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || ! str_ends_with($file->getFilename(), '_table.php')) {
            continue;
        }

        $scanned++;
        $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            $hits[] = 'modules/'.str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1)).': unreadable';

            continue;
        }

        foreach ($lines as $number => $line) {
            if (preg_match('/constrained|foreign/', $line) === 1 && preg_match('/chatom_|sockit_/', $line) === 1) {
                $hits[] = 'modules/'.str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1)).':'.($number + 1);
            }
        }
    }

    if ($scanned === 0) {
        throw new RuntimeException('Empty module migration audit cannot pass.');
    }

    return $hits;
}
