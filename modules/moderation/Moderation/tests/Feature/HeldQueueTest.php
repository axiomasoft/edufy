<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Queue\QueueSlaMetric;
use Moderation\Application\Queue\RescreenHeldJob;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Events\ModerationProviderUnconfigured;
use Moderation\Domain\Models\HeldContent;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\TestCase;

final class HeldQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfigured_provider_enqueues_without_case_and_alerts_once(): void
    {
        $published = [];
        $this->app->instance(EventBus::class, new class($published) implements EventBus
        {
            public function __construct(private array &$published) {}

            public function publish(DomainEvent $event): void
            {
                $this->published[] = $event;
            }
        });
        $this->app->instance(EntitlementPort::class, new class implements EntitlementPort
        {
            public function isAgentEnabled(string $schoolId, string $agentCode): bool
            {
                return false;
            }

            public function creditGrant(string $schoolId): ?string
            {
                return null;
            }
        });
        $school = School::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            $result = app(PrescreenGate::class)->screen(request: [
                'school_id' => $school->id,
                'surface' => 'class_community',
                'content_ref' => 'post-1',
                'body' => 'hello',
                'age_band' => 'child',
                'minor_surface' => true,
            ]);
            self::assertSame('held', $result['state']);
            self::assertTrue($result['unconfigured']);
            self::assertArrayNotHasKey('case_id', $result);
            self::assertSame(1, HeldContent::query()->where('school_id', $school->id)->whereNull('case_id')->count());
        });
        self::assertCount(1, array_filter($published, fn (DomainEvent $event): bool => $event instanceof ModerationProviderUnconfigured));
    }

    public function test_manual_resolution_closes_held_without_case(): void
    {
        $school = School::factory()->create();
        $held = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): HeldContent => HeldContent::query()->create([
            'school_id' => $school->id,
            'surface' => 'school_community',
            'content_ref' => 'post-2',
            'body' => 'held',
            'original_body' => 'held',
            'request_id' => 'req-1',
            'status' => HeldContentStatus::Held,
            'minor_surface' => true,
        ]));
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($held): void {
            app(ResolveHeldContent::class)->execute(heldId: $held->id, resolution: ['verdict' => 'allow', 'original_body' => 'held'], actorId: null);
            self::assertSame(HeldContentStatus::Resolved, $held->fresh()->status);
        });
    }

    public function test_rescreen_applies_verdict_when_provider_restored(): void
    {
        $school = School::factory()->create();
        $held = app(TenantContext::class)->runFor(new TenantKey('school', $school->id), fn (): HeldContent => HeldContent::query()->create([
            'school_id' => $school->id,
            'surface' => 'club',
            'content_ref' => 'post-3',
            'body' => 'held',
            'original_body' => 'held',
            'request_id' => 'req-old',
            'status' => HeldContentStatus::Held,
            'minor_surface' => true,
        ]));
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
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($held): void {
            self::assertSame(1, app(RescreenHeldJob::class)->handle(heldId: $held->id));
            self::assertSame(HeldContentStatus::Resolved, $held->fresh()->status);
        });
    }

    public function test_sla_metric_reads_setting(): void
    {
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $school = School::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            $snapshot = app(QueueSlaMetric::class)->snapshot(schoolId: $school->id);
            self::assertSame(24, $snapshot['sla_hours']);
        });
    }
}
