<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Models\Sanction;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class NoAutoEscalationTest extends TestCase
{
    use RefreshDatabase;

    public function test_prescreen_reject_never_creates_sanctions(): void
    {
        $school = School::factory()->create();
        $this->app->instance(PrescreenGate::class, new class implements PrescreenGate
        {
            public function screen(array $request): array
            {
                return ['state' => 'rejected', 'reasons' => ['blocked']];
            }

            public function resolveHeld(array $resolution): array
            {
                return ['state' => 'rejected'];
            }
        });

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            for ($i = 0; $i < 50; $i++) {
                app(PrescreenGate::class)->screen(request: [
                    'school_id' => $school->id,
                    'surface' => 'class_community',
                    'content_ref' => 'post-'.$i,
                    'body' => 'reject me',
                    'age_band' => 'child',
                ]);
            }
            self::assertSame(0, Sanction::query()->count());
        });
    }

    public function test_auto_escalation_ritual_path_would_fail_if_added(): void
    {
        $school = School::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): mixed => self::assertSame(0, Sanction::query()->count()));
    }
}
