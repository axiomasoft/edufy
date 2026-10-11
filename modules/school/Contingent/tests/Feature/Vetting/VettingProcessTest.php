<?php

declare(strict_types=1);

use Contingent\Application\Ports\Identity\SchoolPermissionReader;
use Contingent\Application\Ports\Platform\SettingsPort;
use Contingent\Contracts\PrescreenPort;
use Contingent\Contracts\SanctionGate;
use Contingent\Contracts\VettingProcess;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Contingent\Infrastructure\Ports\UnconfiguredPrescreenPort;
use Contingent\Tests\Support\ScriptedFiles;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolContextResolver;

it('SC-VETTING-001 keeps an applicant inactive until a school reviewer approves the vetting record', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;
    $reviewer = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant, $reviewer): void {
        SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $reviewer, 'position' => 'admin', 'is_active' => true]);
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant, 'documents' => []], actorId: $applicant);

        expect(StaffVerification::query()->findOrFail($id)->status->value)->toBe('submitted')
            ->and(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeFalse();

        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_allow', verificationId: $id, payload: ['verdict' => 'allow'], actorId: null);

        expect(fn () => $vetting->fire(edge: 'vetting.approve', verificationId: $id, payload: [], actorId: $applicant))
            ->toThrow(LogicException::class, 'Policy отклонила переход.');
        expect(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeFalse();
        app(SchoolContextResolver::class)->runForSchool(userId: $reviewer, schoolId: $school, operation: function () use ($reviewer, $vetting, $id): void {
            expect(app(SchoolPermissionReader::class)->actorIdsFor(permission: 'app.contingent.vetting.review'))->toContain($reviewer);
            $vetting->fire(edge: 'vetting.approve', verificationId: $id, payload: [], actorId: $reviewer);
        });

        expect(StaffVerification::query()->findOrFail($id)->status->value)->toBe('approved')
            ->and(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeTrue();
    });
});

it('rejects a duplicate open verification for the same school staff member', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);

        expect(fn () => $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant))
            ->toThrow(QueryException::class);
    });
});

it('SC-VETTING-002 denies fast track while the moderation sanction owner does not answer', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    // C1.1: sanctions are moderation facts behind a wire client; an unreachable owner fails closed, nothing is created.
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        expect(fn () => app(VettingProcess::class)->fastTrack(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant))
            ->toThrow(CapabilityUnavailable::class, 'moderation.teaching_sanction_lookup.has_blocking_sanction');
        expect(StaffVerification::query()->count())->toBe(0);
    });
});

it('fails closed without a transition when the moderation prescreen owner does not answer', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);

        expect(fn () => $vetting->startPrescreen(verificationId: $id))->toThrow(CapabilityUnavailable::class, 'moderation.prescreen.request')
            ->and(StaffVerification::query()->findOrFail($id)->status->value)->toBe('submitted');
    });
});

it('sends an unconfigured prescreen to human review with an explicit incomplete flag', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        // C1.1: the school binds the moderation wire client; the unconfigured provider result is scripted here.
        app()->instance(PrescreenPort::class, new UnconfiguredPrescreenPort);
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);

        expect($vetting->startPrescreen(verificationId: $id))->toBe('in_review')
            ->and(StaffVerification::query()->findOrFail($id)->review_notes)->toContain('Пре-скрин не завершён');
    });
});

it('returns rejected prescreen materials for changes instead of rejecting the applicant', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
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

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);
        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_hold', verificationId: $id, payload: ['verdict' => 'hold', 'case_id' => 'case-1'], actorId: null);

        expect(fn () => $vetting->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'another-case']))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
        expect($vetting->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'case-1']))->toBe('in_review');
    });
});

it('SC-VETTING-003 reuses only the same applicant approved verification in another school when sanctions permit it', function (): void {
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
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolA), function () use ($schoolA, $applicant, $otherApplicant): void {
            $sourceStaff = SchoolStaff::factory()->create(['school_id' => $schoolA, 'user_id' => $applicant]);
            StaffVerification::factory()->create(['school_id' => $schoolA, 'school_staff_id' => $sourceStaff->id, 'status' => 'approved']);
            $otherStaff = SchoolStaff::factory()->create(['school_id' => $schoolA, 'user_id' => $otherApplicant]);
            StaffVerification::factory()->create(['school_id' => $schoolA, 'school_staff_id' => $otherStaff->id, 'status' => 'approved']);
        });

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolB), function () use ($schoolB, $applicant): void {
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

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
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

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($applicant, $school): void {
        $verification = StaffVerification::query()->where('school_id', $school)->firstOrFail();

        expect($verification->status->value)->toBe('in_review')
            ->and($verification->review_notes)->toContain('Пре-скрин не завершён')
            ->and(SchoolStaff::query()->where('user_id', $applicant)->where('school_id', $school)->value('is_active'))->toBeFalse();
    });
});

it('clears the school context when the all-schools expiry job fails', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant], actorId: $applicant);
        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_hold', verificationId: $id, payload: ['verdict' => 'hold', 'case_id' => 'failed-case'], actorId: null);
        StaffVerification::query()->whereKey($id)->update(['updated_at' => now()->subMinutes(61)]);
    });

    $tenant = app(TenantContext::class);
    $defaultSource = app(ScheduleSource::class);
    $defaultSettings = app(SettingsPort::class);
    $source = Mockery::mock(ScheduleSource::class);
    $source->shouldReceive('activeSchoolIds')->once()->with(null, 100)->andReturn([$school]);
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->times(3)->andReturnUsing(function () use ($tenant, $school): never {
        expect($tenant->key()->storedId())->toBe($school);
        throw new RuntimeException('expiry failure fixture');
    });
    app()->instance(ScheduleSource::class, $source);
    app()->instance(SettingsPort::class, $settings);

    try {
        try {
            Artisan::call('contingent:expire-prescreen-holds-all');
        } catch (RuntimeException) {
            // Artisan может вернуть код ошибки либо пробросить исключение; в обоих
            // случаях finally tenant context обязан быть очищен.
        }
        expect(fn () => $tenant->key()->storedId())->toThrow(LogicException::class);
    } finally {
        app()->instance(ScheduleSource::class, $defaultSource);
        app()->instance(SettingsPort::class, $defaultSettings);
    }
});

it('attaches submitted document scans to the verification morph target', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        $files = ScriptedFiles::bind();
        $file = $files->upload($school);
        $id = app(VettingProcess::class)->submit(payload: ['school_id' => $school, 'user_id' => $applicant, 'document_file_ids' => [$file]], actorId: $applicant);

        expect($files->attachment($file))->toBe(['type' => StaffVerification::class, 'id' => $id]);
    });
});

it('resubmits only corrected materials, clears an old prescreen correlation, and stores redacted content', function (): void {
    $school = School::factory()->create()->id;
    $applicant = User::factory()->create()->id;

    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $applicant): void {
        $files = ScriptedFiles::bind();
        $oldFile = $files->upload($school);
        $newFile = $files->upload($school);
        $vetting = app(VettingProcess::class);
        $id = $vetting->submit(payload: ['school_id' => $school, 'user_id' => $applicant, 'documents' => ['profile' => 'original sensitive text'], 'document_file_ids' => [$oldFile]], actorId: $applicant);
        $vetting->fire(edge: 'vetting.start_prescreen', verificationId: $id, payload: [], actorId: null);
        $vetting->fire(edge: 'vetting.prescreen_hold', verificationId: $id, payload: ['verdict' => 'hold', 'case_id' => 'old-case'], actorId: null);
        $vetting->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'reject', 'case_id' => 'old-case']);

        $vetting->fire(edge: 'vetting.resubmit', verificationId: $id, payload: ['documents' => ['profile' => 'corrected text'], 'document_file_ids' => [$newFile]], actorId: $applicant);

        expect(StaffVerification::query()->findOrFail($id)->documents)->toBe(['profile' => 'corrected text'])
            ->and(StaffVerification::query()->findOrFail($id)->case_id)->toBeNull()
            ->and(StaffVerification::query()->findOrFail($id)->request_id)->toBeNull()
            ->and($files->attachment($oldFile)['id'])->toBeNull()
            ->and($files->attachment($newFile)['id'])->toBe($id);

        $port = new class implements PrescreenPort
        {
            /** @var array<string, mixed> */
            public array $verification = [];

            public function start(array $verification): array
            {
                $this->verification = $verification;

                return ['verdict' => 'allow', 'request_id' => 'new-request', 'content_out' => 'corrected [redacted] text'];
            }
        };
        $defaultPort = app(PrescreenPort::class);
        app()->instance(PrescreenPort::class, $port);

        try {
            $vetting = app(VettingProcess::class);
            expect($vetting->startPrescreen(verificationId: $id))->toBe('in_review')
                ->and($port->verification['documents'])->toBe(['profile' => 'corrected text'])
                ->and(StaffVerification::query()->findOrFail($id)->prescreen_content)->toBe('corrected [redacted] text');
            expect(fn () => $vetting->applyModerationResolution(verificationId: $id, resolution: ['verdict' => 'allow', 'case_id' => 'old-case']))
                ->toThrow(LogicException::class);
            expect(StaffVerification::query()->findOrFail($id)->status->value)->toBe('in_review');
        } finally {
            app()->instance(PrescreenPort::class, $defaultPort);
        }
    });
});
