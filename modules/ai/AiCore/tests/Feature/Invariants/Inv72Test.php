<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\InteractiveConsentGate;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/interactive-support.php';

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

describe('AiCoreInvariants inv 72', function (): void {
    it('checks the consent ceiling before a session can rise above library_assist', function (): void {
        $source = (string) file_get_contents((new ReflectionClass(ResolveStartMode::class))->getFileName());
        $consentAt = strpos($source, 'consentCeiling');
        $variantAt = strpos($source, 'requestedVariant');
        expect($consentAt)->toBeInt()->toBeLessThan($variantAt)
            ->and($source)->toContain('InteractiveConsentGate')
            ->and(interactiveConsentCeilingViolations())->toBe(0);

        $school = School::factory()->create();
        $student = User::factory()->create();
        $ceiling = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): RealtimeMediaMode => app(InteractiveConsentGate::class)->maximumMode(
            studentId: $student->id,
            schoolId: $school->id,
        ));

        expect($ceiling->rank())->toBeLessThanOrEqual(RealtimeMediaMode::LibraryAssist->rank());
    });

    it('negative ritual: a hybrid session without biometric consent is a ceiling violation', function (): void {
        $school = School::factory()->create();
        $student = User::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
            AiSession::query()->create([
                'student_id' => $student->id,
                'school_id' => $school->id,
                'status' => AiSessionStatus::Active,
                'realtime_media_mode' => RealtimeMediaMode::Hybrid,
                'started_at' => now(),
            ]);
        });

        expect(interactiveConsentCeilingViolations())->toBe(1);
    });
});
