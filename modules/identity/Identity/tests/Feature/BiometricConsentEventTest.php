<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Identity\Tests\Support\CarrierAuditProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class BiometricConsentEventTest extends TestCase
{
    use RefreshDatabase;

    public function test_commits_revocation_and_minimal_event_in_the_same_owner_transaction(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $request = $this->request();
            $service = app(ConsentService::class);
            $service->grant($request);
            $this->assertSame(0, DB::table('carrier_outbox')->where('name', 'identity.biometric_consent.revoked')->count());
            $revocation = $service->revoke($request);
            $event = DB::table('carrier_outbox')->where('name', 'identity.biometric_consent.revoked')->sole();
            $this->assertSame('identity.biometric_consent.revoked', $event->name);
            $this->assertSame(['consent_id' => $revocation->id, 'student_id' => $request->studentId], json_decode($event->payload, true));
            $this->assertSame($request->actorId, $event->actor_id);
            $this->assertSame(2, Consent::query()->count());
            $this->assertSame(2, CarrierAuditProbe::query()->whereNull('carrier_audit.school_id')->count());
        });
    }

    public function test_rollback_discards_consent_audit_and_event_together(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $request = $this->request();
            try {
                DB::transaction(function () use ($request): void {
                    app(ConsentService::class)->revoke($request);
                    $this->assertSame(1, DB::table('carrier_outbox')->where('name', 'identity.biometric_consent.revoked')->count());
                    throw new RuntimeException('abort consent transaction');
                });
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== 'abort consent transaction') {
                    throw $error;
                }
            }
            $this->assertSame(0, Consent::query()->count());
            $this->assertSame(0, DB::table('carrier_outbox')->count());
            $this->assertSame(0, CarrierAuditProbe::query()->whereNull('carrier_audit.school_id')->count());
        });
    }

    private function request(): ConsentRequest
    {
        $parent = User::factory()->create()->id;
        $student = User::factory()->create()->id;
        ParentLink::factory()->create(['parent_id' => $parent, 'student_id' => $student]);

        return new ConsentRequest($parent, $student, 'ai_video_biometric', ConsentScope::Platform, null, 'v1');
    }
}
