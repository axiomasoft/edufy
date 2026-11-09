<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    InteractiveWorld::bind();
});

describe('AiCoreInteractiveSchema settings', function (): void {
    it('reads interactive set_ keys with canonical defaults', function (): void {
        $school = SchoolRef::create();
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
            $student = UserRef::create();

            return app(ConsentService::class)->isGranted(
                studentId: $student->id,
                type: 'ai_video_biometric',
            );
        });

        expect($granted)->toBeFalse();
    });
});
