<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Infrastructure\Reconcile\OrphanReferences;
use SchoolOrg\Tests\Support\AuditRecord;
use SchoolOrg\Tests\Support\CanonicalAccount;

uses(RefreshDatabase::class);

// C1.1 Done: reconcile job of orphan K1 references without CASCADE (A3.1-5). School rows are educational history:
// the job reports rows whose account is no longer canonical, records one audit finding and deletes nothing.
it('reports and audits orphan account references without deleting school rows', function (): void {
    CanonicalAccount::acceptCanonicalReferences();
    $kept = (string) Str::uuid7();
    $gone = (string) Str::uuid7();
    $school = School::factory()->create();
    $other = School::factory()->create();
    $tenant = app(TenantContext::class);
    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $kept, $gone): void {
        $event = SchoolEvent::factory()->create(['school_id' => $school->id, 'organizer_id' => $kept]);
        SchoolEventParticipant::factory()->create(['event_id' => $event->id, 'user_id' => $gone]);
        SchoolEvent::factory()->count(2)->create(['school_id' => $school->id, 'organizer_id' => $gone]);
    });
    $tenant->runFor(new TenantKey('school', $other->id), fn () => SchoolEvent::factory()->create(['school_id' => $other->id, 'organizer_id' => $gone]));

    expect(app(OrphanReferences::class)->guardedColumns())->toHaveKey('org_school_events.organizer_id');
    $this->artisan('school:reconcile-orphans --no-record')->expectsOutputToContain('"orphans":[]')->assertSuccessful();

    CanonicalAccount::absent($gone);
    $this->artisan('school:reconcile-orphans')
        ->expectsOutputToContain('"orphans":{"org_school_event_participants.user_id":["'.$gone.'"],"org_school_events.organizer_id":["'.$gone.'"]},"orphan_rows":4')
        ->assertSuccessful();

    expect($tenant->runFor(TenantKey::platform(), fn (): int => AuditRecord::query()->where('action', 'school.reconcile.orphans_found')->count()))->toBe(1)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): int => SchoolEvent::query()->count()))->toBe(3)
        ->and($tenant->runFor(new TenantKey('school', $other->id), fn (): int => SchoolEvent::query()->count()))->toBe(1);
});
