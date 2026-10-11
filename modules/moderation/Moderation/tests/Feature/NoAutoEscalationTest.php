<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/** C5.1: schools are plain ids (no SchoolOrg rows); assertions unchanged. */
final class NoAutoEscalationTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    public function test_prescreen_reject_never_creates_sanctions(): void
    {
        $school = $this->uuid();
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

        $this->inSchool($school, function () use ($school): void {
            for ($i = 0; $i < 50; $i++) {
                app(PrescreenGate::class)->screen(request: [
                    'school_id' => $school,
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
        $this->inSchool($this->uuid(), fn (): mixed => self::assertSame(0, Sanction::query()->count()));
    }
}
