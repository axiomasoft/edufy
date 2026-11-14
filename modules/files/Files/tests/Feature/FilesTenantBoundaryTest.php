<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Files\Application\Binding\BindingLocks;
use Files\Application\ScopeTenant;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

function polishFilesSchool(): string
{
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared('CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;');

    return '01920000-0000-7000-8000-0000000000a1';
}

it('refuses malformed school scopes before platform file access', function (): void {
    $scope = app(ScopeTenant::class);
    foreach ([null, '', 'not-a-uuid', "01920000-0000-7000-8000-0000000000a1\n"] as $id) {
        $called = false;
        expect(fn () => $scope->run('school', $id, function () use (&$called): void {
            $called = true;
        }))->toThrow(InvalidArgumentException::class);
        expect($called)->toBeFalse();
    }
    $school = polishFilesSchool();
    expect($scope->run('school', $school, fn () => app(TenantContext::class)->key()->storedId()))->toBe($school)
        ->and($scope->run('platform', null, fn () => app(TenantContext::class)->key()->storedId()))->toBeNull();
});

it('does not lock another schools prepared attachment from a foreign file id', function (): void {
    $school = polishFilesSchool();
    $foreignSchool = (string) Str::uuid7();
    $file = app(TenantContext::class)->runFor(new TenantKey('school', $foreignSchool), fn () => File::factory()->create([
        'school_id' => $foreignSchool,
        'uploaded_by' => (string) Str::uuid7(),
    ]));
    $prepared = PreparedAttachment::query()->create([
        'operation_id' => (string) Str::uuid7(), 'caller_service' => 'school', 'object_type' => 'note',
        'object_id' => (string) Str::uuid7(), 'actor_account_id' => $file->uploaded_by,
        'purpose' => 'attachments.prepare', 'scope_type' => 'school', 'scope_id' => $foreignSchool,
        'expires_at' => now()->addHour(),
    ]);
    PreparedAttachmentFile::query()->create([
        'prepared_id' => $prepared->id, 'file_version_id' => $file->id,
        'expected_version_number' => 1, 'position' => 0,
    ]);
    config(['database.connections.polish_files_peer' => config('database.connections.pgsql')]);
    $peer = DB::connection('polish_files_peer');
    $peer->beginTransaction();
    try {
        $peer->select('select id from att_prepared_attachments where id = ? for update', [$prepared->id]);
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($file): void {
            DB::transaction(function () use ($file): void {
                DB::statement("SET LOCAL lock_timeout = '150ms'");
                BindingLocks::acquire([$file->id]);
            });
        });
        expect($peer->transactionLevel())->toBe(1);
    } finally {
        $peer->rollBack();
        DB::purge('polish_files_peer');
    }
});
