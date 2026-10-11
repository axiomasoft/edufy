<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Queue\QueueSlaMetric;
use Moderation\Application\Queue\RescreenHeldJob;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * C5.1: the held queue on moderation's own carriers. The provider alert is asserted in the owner-local outbox
 * (carrier_outbox) instead of a scripted bus; schools are plain ids (no SchoolOrg rows), settings come from the local
 * Platform policy snapshot (B4.1) instead of Platform seeders.
 */
final class HeldQueueTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    private string $schoolId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installCanonicalReferenceStub();
        $this->scriptOwners();
        $this->schoolId = $this->uuid();
    }

    public function test_unconfigured_provider_enqueues_without_case_and_alerts_once(): void
    {
        $this->inSchool($this->schoolId, function (): void {
            $result = app(PrescreenGate::class)->screen(request: [
                'school_id' => $this->schoolId,
                'surface' => 'class_community',
                'content_ref' => 'post-1',
                'body' => 'hello',
                'age_band' => 'child',
                'minor_surface' => true,
            ]);
            self::assertSame('held', $result['state']);
            self::assertTrue($result['unconfigured']);
            self::assertArrayNotHasKey('case_id', $result);
            self::assertSame(1, HeldContent::query()->where('school_id', $this->schoolId)->whereNull('case_id')->count());
        });
        $alerts = $this->outbox('moderation.provider.unconfigured');
        self::assertCount(1, $alerts);
        self::assertSame($this->schoolId, $alerts[0]['school_id']);
    }

    public function test_commerce_owner_down_still_holds_instead_of_failing_the_mandatory_gate(): void
    {
        $this->app->instance(EntitlementPort::class, new class implements EntitlementPort
        {
            public function isAgentEnabled(string $schoolId, string $agentCode): bool
            {
                throw new CapabilityUnavailable('moderation.commerce.entitlements.check', 'commerce', 'down');
            }

            public function creditGrant(string $schoolId): ?string
            {
                return null;
            }
        });
        $this->inSchool($this->schoolId, function (): void {
            $result = app(PrescreenGate::class)->screen(request: [
                'school_id' => $this->schoolId, 'surface' => 'club', 'content_ref' => 'post-c',
                'body' => 'crisis words', 'age_band' => 'teen', 'minor_surface' => true,
            ]);
            self::assertSame('held', $result['state']);
            self::assertSame(1, HeldContent::query()->count());
        });
    }

    public function test_manual_resolution_closes_held_without_case(): void
    {
        $held = $this->held('post-2', 'req-1');
        $this->inSchool($this->schoolId, function () use ($held): void {
            app(ResolveHeldContent::class)->execute(heldId: $held->id, resolution: ['verdict' => 'allow', 'original_body' => 'held'], actorId: null);
            self::assertSame(HeldContentStatus::Resolved, $held->fresh()->status);
        });
    }

    public function test_rescreen_applies_verdict_when_provider_restored(): void
    {
        $held = $this->held('post-3', 'req-old');
        $this->app->instance(PrescreenGate::class, new class implements PrescreenGate
        {
            public function screen(array $request): array
            {
                return ['state' => 'published', 'published_body' => 'approved'];
            }

            public function resolveHeld(array $resolution): array
            {
                return ['state' => 'published'];
            }
        });
        $this->inSchool($this->schoolId, function () use ($held): void {
            self::assertSame(1, app(RescreenHeldJob::class)->handle(heldId: $held->id));
            self::assertSame(HeldContentStatus::Resolved, $held->fresh()->status);
        });
    }

    public function test_sla_metric_reads_setting(): void
    {
        $this->policy('school', $this->schoolId);
        $this->inSchool($this->schoolId, function (): void {
            $snapshot = app(QueueSlaMetric::class)->snapshot(schoolId: $this->schoolId);
            self::assertSame(24, $snapshot['sla_hours']);
        });
    }

    private function held(string $ref, string $request): HeldContent
    {
        return $this->inSchool($this->schoolId, fn (): HeldContent => HeldContent::query()->create([
            'school_id' => $this->schoolId,
            'surface' => 'school_community',
            'content_ref' => $ref,
            'body' => 'held',
            'original_body' => 'held',
            'request_id' => $request,
            'status' => HeldContentStatus::Held,
            'minor_surface' => true,
        ]));
    }
}
