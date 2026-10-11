<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\SettingsPort;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->seed(SchoolOrgScopeLevelsSeeder::class);
});

describe('AiCoreInteractiveSchema settings', function (): void {
    it('reads interactive set_ keys with canonical defaults', function (): void {
        $school = School::factory()->create();
        $settings = app(SettingsPort::class);

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($settings, $school): void {
            expect($settings->resolve('realtime_tutor.require_biometric_consent_for_avatar', ['school' => $school->id]))->toBeTrue()
                ->and($settings->resolve('realtime_tutor.default_variant', ['school' => $school->id]))->toBe('library_assist')
                ->and($settings->resolve('ai.session_idle_timeout_minutes', ['school' => $school->id]))->toBe(30)
                ->and($settings->resolve('ai.allow_cross_border_interactive', ['school' => $school->id]))->toBeFalse();
        });

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($settings): void {
            expect($settings->resolve('ai.session_idle_timeout_minutes', []))->toBe(30)
                ->and($settings->resolve('privacy.ai_session_retention_days'))->toBe(0)
                ->and($settings->resolve('privacy.ai_vlm_result_retention_days'))->toBe(0);
        });
    });

    it('treats ai_video_biometric consent as not granted by default', function (): void {
        $granted = app(TenantContext::class)->runFor(TenantKey::platform(), function (): bool {
            $student = User::factory()->create();

            return app(ConsentService::class)->isGranted(
                studentId: $student->id,
                type: 'ai_video_biometric',
            );
        });

        expect($granted)->toBeFalse();
    });
});
