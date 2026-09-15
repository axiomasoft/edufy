<?php

declare(strict_types=1);

use Contingent\Contracts\SanctionGate;
use Contingent\Contracts\VettingProcess;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

it('keeps an applicant inactive until a school reviewer approves the vetting record', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;
    $reviewer = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant, $reviewer): void {
        SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $reviewer, 'position' => 'Admin', 'is_active' => true]);
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant, 'documents' => []], actorId: $applicant);

        expect(StaffVerification::query()->findOrFail($id)->status->value)->toBe('submitted')
            ->and(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeFalse();

        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_allow', verificationId: $id, payload: ['verdict' => 'allow'], actorId: null);

        expect(fn () => $vetting->fire(edge: 'vetting.approve', verificationId: $id, payload: [], actorId: $applicant))
            ->toThrow(LogicException::class, 'Policy отклонила переход.');
        expect(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeFalse();
        $vetting->fire(edge: 'vetting.approve', verificationId: $id, payload: [], actorId: $reviewer);

        expect(StaffVerification::query()->findOrFail($id)->status->value)->toBe('approved')
            ->and(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeTrue();
    });
});

it('rejects a duplicate open verification for the same school staff member', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);

        expect(fn () => $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant))
            ->toThrow(QueryException::class);
    });
});

it('denies fast track while the sanction port has no configured implementation', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        expect(fn () => app(VettingProcess::class)->fastTrack(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant))->toThrow(LogicException::class, 'Guard отклонил создание.');
    });
});

it('sends an unconfigured prescreen to human review with an explicit incomplete flag', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);

        expect($vetting->startPrescreen(verificationId: $id))->toBe('in_review')
            ->and(StaffVerification::query()->findOrFail($id)->review_notes)->toContain('Пре-скрин не завершён');
    });
});

it('returns rejected prescreen materials for changes instead of rejecting the applicant', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);
        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);

        expect($vetting->fire(edge: 'vetting.prescreen_reject', verificationId: $id, payload: ['verdict' => 'reject', 'reasons' => ['Нечитаемый документ']], actorId: null))->toBe('changes_requested')
            ->and(StaffVerification::query()->findOrFail($id)->status->value)->toBe('changes_requested')
            ->and(StaffVerification::query()->findOrFail($id)->review_notes)->toBe('Нечитаемый документ');
    });
});

it('accepts an asynchronous moderation resolution only for the saved hold case', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);
        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_hold', verificationId: $id, payload: ['verdict' => 'hold', 'case_id' => 'case-1'], actorId: null);

        expect(fn () => $vetting->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'another-case']))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
        expect($vetting->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1']))->toBe('in_review');
    });
});

it('reuses only the same applicant approved verification in another school when sanctions permit it', function (): void {
    $schoolA = School::factory()->create()->id;
    $schoolB = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;
    $otherApplicant = User::factory()->create()->id;

    $defaultSanctionGate = app(SanctionGate::class);
    app()->instance(SanctionGate::class, new class implements SanctionGate
    {
        public function permitsFastTrack(string $userId): bool
        {
            return true;
        }
    });

    try {
        app(TenantContext::class)->runForSchool(schoolId: $schoolA, operation: function () use ($schoolA, $applicant, $otherApplicant): void {
            $sourceStaff = SchoolStaff::factory()->create(['school_id' => $schoolA, 'user_id' => $applicant]);
            StaffVerification::factory()->create(['school_id' => $schoolA, 'school_staff_id' => $sourceStaff->id, 'status' => 'approved']);
            $otherStaff = SchoolStaff::factory()->create(['school_id' => $schoolA, 'user_id' => $otherApplicant]);
            StaffVerification::factory()->create(['school_id' => $schoolA, 'school_staff_id' => $otherStaff->id, 'status' => 'approved']);
        });

        app(TenantContext::class)->runForSchool(schoolId: $schoolB, operation: function () use ($schoolB, $applicant): void {
            $id = app(VettingProcess::class)->fastTrack(payload: ['school_id' => $schoolB, 'user_id' => $applicant], actorId: $applicant);

            expect(StaffVerification::query()->findOrFail($id)->status->value)->toBe('in_review')
                ->and(StaffVerification::query()->findOrFail($id)->reused_from_verification_id)->not->toBeNull();
        });
    } finally {
        app()->instance(SanctionGate::class, $defaultSanctionGate);
    }
});

it('expires a prescreen hold into review without approving the applicant', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);
        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_hold', verificationId: $id, payload: ['verdict' => 'hold', 'case_id' => 'case-1'], actorId: null);
        StaffVerification::query()->whereKey($id)->update(['updated_at' => now()->subMinutes(61)]);
    });

    $defaultSettings = app(SettingsPort::class);
    app()->instance(SettingsPort::class, new class implements SettingsPort
    {
        public function resolve(string $key, array $scopeIds = []): mixed
        {
            return 60;
        }

        public function resolveMany(array $keys, array $scopeIds = []): array
        {
            return [];
        }

        public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
        {
            return [];
        }

        public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void {}

        public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void {}

        public function registerScope(string $level, callable $authorize): void {}

        public function registerParents(string $level, callable $parents): void {}
    });

    try {
        Artisan::call('contingent:expire-prescreen-holds', ['schoolId' => $school]);
    } finally {
        app()->instance(SettingsPort::class, $defaultSettings);
    }

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($applicant, $school): void {
        $verification = StaffVerification::query()->where('school_id', $school)->firstOrFail();

        expect($verification->status->value)->toBe('in_review')
            ->and($verification->review_notes)->toContain('Пре-скрин не завершён')
            ->and(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeFalse();
    });
});

it('attaches submitted document scans to the verification morph target', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runForSchool(schoolId: $school, operation: function () use ($school, $applicant): void {
        $file = File::factory()->create(['school_id' => $school, 'uploaded_by' => $applicant]);
        $id = app(VettingProcess::class)->submit(payload: ['school_id' => $school, 'user_id' => $applicant, 'document_file_ids' => [$file->id]], actorId: $applicant);

        expect($file->fresh()->attachable_type)->toBe(StaffVerification::class)
            ->and($file->fresh()->attachable_id)->toBe($id);
    });
});
