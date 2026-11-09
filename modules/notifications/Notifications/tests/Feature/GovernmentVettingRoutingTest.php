<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Events\MinistryVettingNotificationRequested;
use Government\Domain\Ministry\Jobs\ExpireMinistryMembershipsJob;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationData;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Platform\Domain\Models\DomainEventOutbox;

uses(RefreshDatabase::class);

it('routes a registered government notice to its addressed adult without documentary contents', function (): void {
    $user = User::factory()->create();
    $bus = Mockery::mock(NotificationBus::class);
    $bus->shouldReceive('notify')->once()->withArgs(function (string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId) use ($user): bool {
        return $recipientId === $user->id && $category->value === 'government' && $schoolId === null
            && array_keys($payload) === ['event_id', 'event_name'] && $payload['event_name'] === 'gov.vetting_notification.requested';
    })->andReturn(new NotificationData(id: (string) Str::uuid7(), createdAt: now()->toDateTimeImmutable(), recipientId: $user->id,
        category: 'government', payload: [], schoolId: null));
    $this->app->instance(NotificationBus::class, $bus);
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($user): void {
        $event = new MinistryVettingNotificationRequested(tenant: app(TenantContext::class), registry: app(EventRegistry::class),
            payload: ['user_id' => $user->id, 'ministry_id' => (string) Str::uuid7(),
                'verification_id' => (string) Str::uuid7(), 'status' => 'expired']);
        $envelope = $event->jsonSerialize();
        $envelope['occurredAt'] = $event->occurredAt;
        app(RouteDomainEventListener::class)->handle(event: new EventEnvelopeData(...$envelope));
    });
});

it('SC-GOV-009 addresses reviewers on submission and only the matching ministry on expiry', function (): void {
    $candidate = User::factory()->create();
    $reviewer = User::factory()->create(['is_platform_admin' => true]);
    $ministry = Ministry::factory()->create();
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($candidate, $reviewer, $ministry): void {
        $id = app(MinistryVettingProcess::class)->submit(payload: [
            'user_id' => $candidate->id, 'ministry_id' => $ministry->id, 'basis_kind' => 'order',
            'basis_reference' => 'Confidential order reference', 'requested_until' => today()->addYear()->toDateString(),
        ], actorId: $candidate->id);
        $events = DomainEventOutbox::query()->where('name', 'gov.vetting_notification.requested')->get();
        expect($events->pluck('payload.user_id')->sort()->values()->all())->toBe(collect([$candidate->id, $reviewer->id])->sort()->values()->all());
        expect(json_encode($events->pluck('payload')))->not->toContain('Confidential order reference');
        $official = MinistryStaff::factory()->create(['ministry_id' => $ministry->id]);
        $foreign = MinistryStaff::factory()->create();
        $expired = MinistryStaff::factory()->create([
            'ministry_id' => $ministry->id, 'appointed_at' => today()->subMonth()->toDateString(), 'expires_at' => today()->subDay()->toDateString(),
        ]);
        app(ExpireMinistryMembershipsJob::class)->handle();
        $expiryIds = DomainEventOutbox::query()->where('name', 'gov.vetting_notification.requested')->get()
            ->filter(fn ($event): bool => $event->payload['status'] === 'expired')->pluck('payload.user_id')->sort()->values()->all();
        expect($expiryIds)->toBe(collect([$expired->user_id, $official->user_id])->sort()->values()->all())
            ->not->toContain($foreign->user_id)->not->toContain($reviewer->id);
    });
});
