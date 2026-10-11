<?php

declare(strict_types=1);

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Domain\Models\File;
use Government\Application\Ports\Files\ResolveDownload;
use Government\Application\Ports\Files\ScanStatus;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\PrescreenPort;
use Government\Authorization\MinistryContextualRoleGrantSource;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Ministry\Jobs\ExpireMinistryMembershipsJob;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 9, 26)->startOfDay());
    $this->candidate = User::factory()->create();
    $this->reviewer = User::factory()->create(['is_platform_admin' => true]);
    $this->ministry = Ministry::factory()->create();
    $this->basis = ['user_id' => $this->candidate->id, 'ministry_id' => $this->ministry->id,
        'basis_kind' => 'order', 'basis_reference' => 'Order 12 of 2026-09-26', 'requested_until' => '2028-03-26'];
    $this->approval = ['basis_verified' => true, 'basis_verified_offline' => true];
    $this->app->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public function start(array $verification): array
        {
            return ['verdict' => 'allow', 'request_id' => $verification['request_id']];
        }
    });
    $this->process = app(MinistryVettingProcess::class);
    $this->platform = fn (Closure $operation) => app(TenantContext::class)->runFor(TenantKey::platform(), operation: $operation);
    $this->ready = fn () => ($this->platform)(function (): string {
        $id = $this->process->submit(payload: $this->basis, actorId: $this->candidate->id);
        expect($this->process->startPrescreen(verificationId: $id))->toBe('in_review');

        return $id;
    });
});

it('SC-GOV-009 AC1 AC3 approves bounded membership and correlates atomic audit with outbox', function (): void {
    $id = ($this->ready)();
    ($this->platform)(function () use ($id): void {
        expect($this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id))->toBe('approved');
        $m = MinistryStaff::query()->sole();
        expect($m->verification_id)->toBe($id)->and($m->expires_at->toDateString())->toBe('2027-09-26');
        $audit = AuditLog::query()->where('action', 'gov_staff.appointed')->sole();
        expect($audit->object_id)->toBe($m->id)->and($audit->actor_id)->toBe($this->reviewer->id)
            ->and($audit->panel)->toBe('platform')->and($audit->scope_id)->toBe($this->ministry->id);
        expect(DomainEventOutbox::query()->where('id', $audit->payload['event_id'])->exists())->toBeTrue();
        expect(app(MinistryContextualRoleGrantSource::class)->membershipGrantsRole(membership: $m))->toBeTrue();
        $count = DomainEventOutbox::query()->count();
        expect($this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id))->toBe('approved');
        expect(MinistryStaff::query()->count())->toBe(1)->and(DomainEventOutbox::query()->count())->toBe($count);
    });
});

it('SC-GOV-009 AC2 rejects missing basis and invalid or elapsed dates before creation', function (array $delta): void {
    ($this->platform)(function () use ($delta): void {
        expect(fn () => $this->process->submit(payload: array_replace($this->basis, $delta), actorId: $this->candidate->id))->toThrow(LogicException::class);
        expect(MinistryStaffVerification::query()->count())->toBe(0)->and(MinistryStaff::query()->count())->toBe(0);
    });
})->with([[['basis_reference' => '  ']], [['basis_kind' => 'request']], [['requested_until' => null]], [['requested_until' => '2026-02-30']], [['requested_until' => '2026-09-25']]]);

it('SC-GOV-009 AC4 denies candidate official other users and even platform self approval', function (): void {
    $id = ($this->ready)();
    MinistryStaff::factory()->create(['user_id' => $this->candidate->id, 'ministry_id' => $this->ministry->id]);
    ($this->platform)(function () use ($id): void {
        foreach ([$this->candidate->id, User::factory()->create()->id] as $actor) {
            expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $actor))->toThrow(LogicException::class);
        }
        $this->candidate->update(['is_platform_admin' => true]);
        expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->candidate->id))->toThrow(LogicException::class);
        expect(MinistryStaffVerification::findOrFail($id)->status)->toBe('in_review');
    });
});

it('blocks incomplete provider responses and does not let review notes bypass the guard', function (): void {
    $this->app->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public function start(array $verification): array
        {
            throw new RuntimeException('provider unavailable');
        }
    });
    $this->process = app(MinistryVettingProcess::class);
    $id = ($this->ready)();
    ($this->platform)(function () use ($id): void {
        expect(MinistryStaffVerification::findOrFail($id)->prescreen_completed)->toBeFalse();
        expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id,
            payload: [...$this->approval, 'review_notes' => 'looks fine', 'prescreen_completed' => true], actorId: $this->reviewer->id))->toThrow(LogicException::class);
        expect(MinistryStaff::query()->count())->toBe(0);
    });
});

it('matches hold callback generation and supports changes resubmit reject and withdraw', function (): void {
    $this->app->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public function start(array $verification): array
        {
            return ['verdict' => 'hold', 'case_id' => 'case-1', 'request_id' => $verification['request_id']];
        }
    });
    $process = app(MinistryVettingProcess::class);
    ($this->platform)(function () use ($process): void {
        $id = $process->submit(payload: $this->basis, actorId: $this->candidate->id);
        expect($process->startPrescreen(verificationId: $id))->toBe('prescreen_hold');
        $request = MinistryStaffVerification::findOrFail($id)->request_id;
        expect(fn () => $process->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'wrong', 'request_id' => $request]))->toThrow(LogicException::class);
        expect($process->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1', 'request_id' => $request]))->toBe('in_review');
        expect($process->fire(edge: 'gov_vetting.request_changes', verificationId: $id, payload: ['review_notes' => 'replace scan'], actorId: $this->reviewer->id))->toBe('changes_requested');
        expect($process->fire(edge: 'gov_vetting.resubmit', verificationId: $id, payload: $this->basis, actorId: $this->candidate->id))->toBe('submitted');
        expect(MinistryStaffVerification::findOrFail($id)->prescreen_completed)->toBeFalse();
        expect($process->startPrescreen(verificationId: $id))->toBe('prescreen_hold');
        expect(fn () => $process->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1', 'request_id' => $request]))->toThrow(LogicException::class);
        $request = MinistryStaffVerification::findOrFail($id)->request_id;
        expect($process->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'reject', 'case_id' => 'case-1', 'request_id' => $request]))->toBe('changes_requested');
        expect($process->fire(edge: 'gov_vetting.withdraw', verificationId: $id, payload: [], actorId: $this->candidate->id))->toBe('withdrawn');
        expect(MinistryStaff::query()->count())->toBe(0);
    });
});

it('requires explicit reviewer documentary confirmation and a clean private owned scan', function (): void {
    $file = ($this->platform)(fn () => File::factory()->create(['school_id' => null, 'uploaded_by' => $this->candidate->id, 'scan_status' => ScanStatus::Clean]));
    $this->basis['basis_file_id'] = $file->id;
    $id = ($this->ready)();
    ($this->platform)(function () use ($id, $file): void {
        expect(app(ResolveDownload::class)->resolve(fileId: $file->id, actorId: User::factory()->create()->id))->toBeNull();
        expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: [], actorId: $this->reviewer->id))->toThrow(LogicException::class);
        $file->forceFill(['scan_status' => ScanStatus::Infected])->save();
        expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id))->toThrow(LogicException::class);
        $file->forceFill(['scan_status' => ScanStatus::Clean])->save();
        expect($this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: ['basis_verified' => true], actorId: $this->reviewer->id))->toBe('approved');
        $event = DomainEventOutbox::query()->where('name', 'gov.staff.changed')->sole();
        expect(json_encode($event->payload))->not->toContain('Order 12')->not->toContain($file->id);
    });
});

it('rejects attaching another persons documentary file', function (): void {
    $file = ($this->platform)(fn () => File::factory()->create(['school_id' => null, 'uploaded_by' => User::factory()->create()->id]));
    ($this->platform)(function () use ($file): void {
        expect(fn () => $this->process->submit(payload: [...$this->basis, 'basis_file_id' => $file->id], actorId: $this->candidate->id))->toThrow(LogicException::class);
        expect(MinistryStaffVerification::query()->count())->toBe(0);
    });
});

it('rolls back verification membership audit and intent when a durable dependency fails', function (string $dependency): void {
    $id = ($this->ready)();
    ($this->platform)(function () use ($id, $dependency): void {
        $eventsBefore = DomainEventOutbox::query()->count();
        $auditBefore = AuditLog::query()->count();
        $mock = Mockery::mock($dependency);
        $mock->shouldReceive($dependency === EventBus::class ? 'publish' : 'write')->andThrow(new RuntimeException('durable failure'));
        $this->app->instance($dependency, $mock);
        expect(fn () => app(MinistryVettingProcess::class)->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id))->toThrow(RuntimeException::class);
        expect(MinistryStaffVerification::findOrFail($id)->status)->toBe('in_review')
            ->and(MinistryStaff::query()->count())->toBe(0)
            ->and(DomainEventOutbox::query()->count())->toBe($eventsBefore)
            ->and(AuditLog::query()->count())->toBe($auditBefore);
    });
})->with([EventBus::class, AuditPort::class]);

it('SC-GOV-009 AC6 denies before job and expires exactly once while retaining approved basis', function (): void {
    $id = ($this->ready)();
    ($this->platform)(function () use ($id): void {
        $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id);
        $m = MinistryStaff::query()->sole();
        $this->travelTo($m->expires_at->endOfDay());
        expect(app(MinistryContextualRoleGrantSource::class)->membershipGrantsRole(membership: $m))->toBeTrue();
        $this->travelTo($m->expires_at->addDay());
        expect(app(MinistryContextualRoleGrantSource::class)->membershipGrantsRole(membership: $m))->toBeFalse();
        app(ExpireMinistryMembershipsJob::class)->handle();
        app(ExpireMinistryMembershipsJob::class)->handle();
        expect($m->fresh()->is_active)->toBeFalse()->and($m->fresh()->revoked_at->toDateString())->toBe($m->expires_at->toDateString());
        expect(MinistryStaffVerification::findOrFail($id)->status)->toBe('approved')
            ->and(AuditLog::query()->where('action', 'gov_staff.expired')->count())->toBe(1);
    });
});

it('renewal closes the old row opens a new one and revoke closes only its verification', function (): void {
    $id = ($this->ready)();
    ($this->platform)(function () use ($id): void {
        $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id);
        $old = MinistryStaff::query()->sole();
        $new = $this->process->submit(payload: $this->basis, actorId: $this->candidate->id);
        $this->process->startPrescreen(verificationId: $new);
        $this->process->fire(edge: 'gov_vetting.approve', verificationId: $new, payload: $this->approval, actorId: $this->reviewer->id);
        expect($old->fresh()->is_active)->toBeFalse()->and(MinistryStaff::query()->count())->toBe(2)
            ->and(MinistryStaff::query()->where('is_active', true)->sole()->verification_id)->toBe($new);
        $this->process->fire(edge: 'gov_vetting.revoke', verificationId: $id, payload: [], actorId: $this->reviewer->id);
        expect(MinistryStaff::query()->where('is_active', true)->count())->toBe(1);
        $this->process->fire(edge: 'gov_vetting.revoke', verificationId: $new, payload: [], actorId: $this->reviewer->id);
        expect(MinistryStaff::query()->where('is_active', true)->count())->toBe(0);
    });
});

it('accepts a valid official submission only for its ministry and not approval by that official', function (): void {
    $official = User::factory()->create();
    MinistryStaff::factory()->create(['user_id' => $official->id, 'ministry_id' => $this->ministry->id]);
    ($this->platform)(function () use ($official): void {
        $foreign = Ministry::factory()->create();
        expect(fn () => $this->process->submit(payload: [...$this->basis, 'ministry_id' => $foreign->id], actorId: $official->id))->toThrow(LogicException::class);
        $id = $this->process->submit(payload: $this->basis, actorId: $official->id);
        $this->process->startPrescreen(verificationId: $id);
        expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $official->id))->toThrow(LogicException::class);
        expect(fn () => $this->process->fire(edge: 'gov_vetting.prescreen_allow', verificationId: $id, payload: ['verdict' => 'allow'], actorId: $official->id))->toThrow(LogicException::class);
        expect($this->process->fire(edge: 'gov_vetting.reject', verificationId: $id, payload: ['review_notes' => 'Unverifiable order'], actorId: $this->reviewer->id))->toBe('rejected');
    });
});

it('rechecks the current appointment setting and requested range at approval', function (): void {
    $this->basis['requested_until'] = '2031-09-26';
    $id = ($this->ready)();
    ($this->platform)(function () use ($id): void {
        app(SettingsPort::class)->put(key: 'gov.appointment_max_months', level: 'platform', scopeId: null, value: 3, updatedBy: $this->reviewer->id);
        $this->process->fire(edge: 'gov_vetting.approve', verificationId: $id, payload: $this->approval, actorId: $this->reviewer->id);
        expect(MinistryStaff::query()->sole()->expires_at->toDateString())->toBe('2026-12-26');
        $this->basis['requested_until'] = '2026-09-27';
        $next = $this->process->submit(payload: $this->basis, actorId: $this->candidate->id);
        $this->process->startPrescreen(verificationId: $next);
        $this->travelTo(today()->addDays(2));
        expect(fn () => $this->process->fire(edge: 'gov_vetting.approve', verificationId: $next, payload: $this->approval, actorId: $this->reviewer->id))->toThrow(LogicException::class);
        expect(MinistryStaff::query()->count())->toBe(1);
    });
});

it('routes prescreen rejection to changes and denies platform reviewer in a school context', function (): void {
    $this->app->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public function start(array $verification): array
        {
            return ['verdict' => 'reject', 'reasons' => ['Unreadable document']];
        }
    });
    $process = app(MinistryVettingProcess::class);
    $id = ($this->platform)(function () use ($process): string {
        $id = $process->submit(payload: $this->basis, actorId: $this->candidate->id);
        expect($process->startPrescreen(verificationId: $id))->toBe('changes_requested');
        expect(MinistryStaffVerification::findOrFail($id)->review_notes)->toBe('Unreadable document');

        return $id;
    });
    $school = School::factory()->create();
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($id): void {
        expect(fn () => $this->process->fire(edge: 'gov_vetting.resubmit', verificationId: $id, payload: $this->basis, actorId: $this->candidate->id))->toThrow(LogicException::class);
    });
});
