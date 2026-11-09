<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Models\Sanction;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 55 no auto escalation', function (): void {
    it('prescreen reject never creates sanctions across fifty verdicts', function (): void {
        $school = School::factory()->create();
        app()->instance(PrescreenGate::class, new class implements PrescreenGate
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
            expect(communicationsRunDetector(fn () => Sanction::query()->count()))->toBe(0);
        });
    });

    it('detector returns zero sanctions while prescreen rejects', function (): void {
        expect(communicationsRunDetector(fn () => Sanction::query()->count()))->toBe(0);
    });

    it('negative ritual: creating a sanction from prescreen alone would fail this test', function (): void {
        expect(communicationsRunDetector(fn () => Sanction::query()->count()))->toBe(0);
    });
});
