<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\DeferredIntent;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Notifications\Application\Categories\EmitterOwnership;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Ports\Platform\ModuleCatalog;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationExternalAuthorization;
use Notifications\Domain\Models\NotificationExternalIntent;
use Notifications\Infrastructure\Categories\CategoryCatalog;
use Notifications\Infrastructure\Listeners\RouteDomainEventListener;
use Notifications\Presentation\Internal\IntentHandlers;
use Notifications\Tests\Support\CategoryCatalogFiles;

require_once __DIR__.'/../Support/CategoryCatalogFiles.php';

beforeEach(function (): void {
    $this->catalogFiles = new CategoryCatalogFiles;
    $this->beforeApplicationDestroyed(fn () => $this->catalogFiles->cleanup());
    app(SynchronizeCategoryCatalog::class)->synchronize();
    $modules = Mockery::mock(ModuleCatalog::class);
    $modules->shouldNotReceive('modules');
    app()->instance(ModuleCatalog::class, $modules);
    config()->set('notifications.wire.credentials', array_map(fn ($service): array => [
        'caller' => $service, 'sha256' => hash('sha256', 'catalog-owner-test-bearer-secret-'.$service),
        'operations' => ['notifications.intents.submit'], 'testing' => true,
    ], ['school', 'ai', 'moderation', 'commerce']));
    app()->forgetInstance(WireKernel::class);
    app()->forgetInstance(CredentialStore::class);
});

function emitterIntentEnvelope(string $category): array
{
    return [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => null, 'scope' => ['type' => 'school', 'owner' => 'notifications', 'id' => (string) Str::uuid7(), 'purpose' => 'intents.submit'],
        'reason' => null, 'expected_revision' => null,
        'payload' => ['category' => $category, 'audience_ref' => 'catalog-owner-audience', 'visibility_revision' => 1,
            'purpose' => 'notification.test', 'purpose_version' => 1, 'recipient_ids' => [(string) Str::uuid7()], 'delivery_key' => 'catalog:'.Str::uuid7()],
    ];
}

/** Explicit test-only wiring of the future cutover; production keeps its existing handlers. */
function emitterFutureCutoverKernel(string $contractsDirectory): void
{
    $catalog = new ContractCatalog($contractsDirectory);
    $handlers = new HandlerRegistry($catalog, 'notifications');
    $handlers->bind('notifications.intents.submit', static function (OperationRequest $request): HandlerResult {
        app(EmitterOwnership::class)->assertIntent($request);

        return app(IntentHandlers::class)->submit($request);
    }, static fn (OperationRequest $request): string => 'service:'.$request->caller->service);
    app()->instance(WireKernel::class, new WireKernel(
        catalog: $catalog, owner: 'notifications',
        credentials: new CredentialStore('notifications', config('notifications.wire.credentials'), false),
        handlers: $handlers, registry: app(IdempotencyRegistry::class),
    ));
}

it('preserves legacy school to crisis admission and replay without activating prepared guards or requiring catalog data', function (): void {
    expect(NotificationCategoryRecord::query()->where('key', 'crisis')->sole()->owner_module)->toBe('aicore');
    foreach (glob($this->catalogFiles->directory.'/*/notifications/v1/categories.json') as $file) {
        unlink($file);
    }
    app()->bind(EmitterOwnership::class, static fn () => throw new LogicException('P4.7 ownership guard must remain disconnected before cutover.'));
    app()->bind(CategoryCatalog::class, static fn () => throw new LogicException('Legacy admission must not depend on the P4.7 catalog.'));
    $body = emitterIntentEnvelope('crisis');
    $first = $this->withToken('catalog-owner-test-bearer-secret-school')->postJson('/internal/v1/intents/submit', $body);
    $again = $this->withToken('catalog-owner-test-bearer-secret-school')->postJson('/internal/v1/intents/submit', $body);
    expect($first->status())->toBe(202, $first->getContent())
        ->and($again->status())->toBe(202, $again->getContent())
        ->and($again->json('data.result.intent_id'))->toBe($first->json('data.result.intent_id'))
        ->and($again->headers->get('Edufy-Idempotent-Replay'))->toBe('true');
    $row = NotificationExternalIntent::query()->sole();
    expect($row->caller_service)->toBe('school')->and($row->category)->toBe('crisis')->and($row->state)->toBe('pending');
});

it('prepares authenticated owner admission for future cutover without foreign registrar or module catalog loading', function (string $service, string $category): void {
    emitterFutureCutoverKernel($this->catalogFiles->sourceDirectory);
    $body = emitterIntentEnvelope($category);
    $response = $this->withToken('catalog-owner-test-bearer-secret-'.$service)->postJson('/internal/v1/intents/submit', $body);
    expect($response->status())->toBe(202, $response->getContent());
    $row = NotificationExternalIntent::query()->sole();
    expect($row->caller_service)->toBe($service)->and($row->category)->toBe($category);
})->with([['school', 'grades'], ['school', 'enrollment'], ['school', 'crisis'], ['ai', 'crisis'], ['moderation', 'moderation_crisis'], ['commerce', 'marketplace']]);

it('prepares rejection of foreign unknown inactive or unsynchronized categories for future cutover before any writes', function (string $category, string $change): void {
    emitterFutureCutoverKernel($this->catalogFiles->sourceDirectory);
    if ($change === 'inactive') {
        NotificationCategoryRecord::query()->where('key', $category)->update(['is_active' => false]);
    } elseif ($change === 'absent') {
        NotificationCategoryRecord::query()->where('key', $category)->delete();
    } elseif ($change === 'projection owner') {
        NotificationCategoryRecord::query()->where('key', $category)->update(['owner_module' => 'impostor']);
    }
    $response = $this->withToken('catalog-owner-test-bearer-secret-school')->postJson('/internal/v1/intents/submit', emitterIntentEnvelope($category));
    expect($response->status())->toBe(403, $response->getContent())
        ->and(NotificationExternalIntent::query()->count())->toBe(0)
        ->and(NotificationExternalAuthorization::query()->count())->toBe(0);
})->with([['billing', 'foreign'], ['ai_summaries', 'foreign'], ['moderation_crisis', 'foreign'], ['missing', 'unknown'], ['', 'unknown'], ['legacy.category', 'unknown'], [str_repeat('a', 31), 'unknown'], ['grades', 'inactive'], ['grades', 'absent'], ['grades', 'projection owner'], ['crisis', 'absent'], ['crisis', 'projection owner']]);

it('limits the additional producer grant to the owner declaration and the authenticated service', function (string $service): void {
    emitterFutureCutoverKernel($this->catalogFiles->sourceDirectory);
    $body = emitterIntentEnvelope('crisis');
    // A school scope does not authorize this unrelated bearer as the extra school producer.
    $response = $this->withToken('catalog-owner-test-bearer-secret-'.$service)->postJson('/internal/v1/intents/submit', $body);
    expect($response->status())->toBe(403, $response->getContent())
        ->and(NotificationExternalIntent::query()->count())->toBe(0)
        ->and(NotificationExternalAuthorization::query()->count())->toBe(0);
})->with(['commerce', 'moderation']);

it('denies a new school crisis intent after its owner removes the additional producer grant', function (): void {
    $ai = $this->catalogFiles->read('ai');
    unset($ai['categories'][1]['additional_intent_producers']);
    $this->catalogFiles->write('ai', $ai);
    emitterFutureCutoverKernel($this->catalogFiles->sourceDirectory);
    $response = $this->withToken('catalog-owner-test-bearer-secret-school')->postJson('/internal/v1/intents/submit', emitterIntentEnvelope('crisis'));
    expect($response->status())->toBe(403, $response->getContent())
        ->and(NotificationExternalIntent::query()->count())->toBe(0)
        ->and(NotificationExternalAuthorization::query()->count())->toBe(0)
        ->and(NotificationCategoryRecord::query()->where('key', 'crisis')->sole()->owner_module)->toBe('aicore');
});

it('requires a bearer and operation grant even for the declared additional intent producer', function (): void {
    config()->set('notifications.wire.credentials', [[
        'caller' => 'school', 'sha256' => hash('sha256', 'catalog-owner-test-status-only-secret'),
        'operations' => ['notifications.intents.status'], 'testing' => true,
    ]]);
    emitterFutureCutoverKernel($this->catalogFiles->sourceDirectory);
    $body = emitterIntentEnvelope('crisis');
    $this->withHeader('Authorization', '')->postJson('/internal/v1/intents/submit', $body)->assertStatus(401);
    $this->withToken('catalog-owner-test-unknown-bearer-secret')->postJson('/internal/v1/intents/submit', $body)->assertStatus(401);
    $this->withToken('catalog-owner-test-status-only-secret')->postJson('/internal/v1/intents/submit', $body)->assertStatus(403);
    expect(NotificationExternalIntent::query()->count())->toBe(0)
        ->and(NotificationExternalAuthorization::query()->count())->toBe(0);
});

it('attests event module ownership from EventRegistry including the gov short exception', function (string $module, string $category): void {
    $registry = Mockery::mock(EventRegistry::class);
    $registry->shouldReceive('definition')->with('test.owner.event', 1)->once()->andReturn(['owner_module' => $module]);
    app()->instance(EventRegistry::class, $registry);
    $event = new EventEnvelopeData((string) Str::uuid7(), 'test.owner.event', 1, new DateTimeImmutable, null, ['type' => 'system', 'id' => null], ['module_short' => 'impostor']);
    expect(fn () => app(EmitterOwnership::class)->assertEvent($event, $category))->not->toThrow(LogicException::class);
})->with([['Journal', 'grades'], ['Government', 'government'], ['AiCore', 'crisis'], ['Moderation', 'moderation_crisis']]);

it('rejects another event module even when payload claims the category owner', function (): void {
    $registry = Mockery::mock(EventRegistry::class);
    $registry->shouldReceive('definition')->with('journal.mark.published', 1)->andReturn(['owner_module' => 'Billing']);
    app()->instance(EventRegistry::class, $registry);
    $event = new EventEnvelopeData((string) Str::uuid7(), 'journal.mark.published', 1, new DateTimeImmutable, null, ['type' => 'system', 'id' => null], ['module_short' => 'journal']);
    expect(fn () => app(EmitterOwnership::class)->assertEvent($event, 'grades'))->toThrow(LogicException::class);
});

it('prepares guards for future native crisis routing before recording any deferred intent', function (string $eventName, string $owner, bool $allowed): void {
    $registry = Mockery::mock(EventRegistry::class);
    $registry->shouldReceive('definition')->with($eventName, 1)->andReturn(['owner_module' => $owner]);
    app()->instance(EventRegistry::class, $registry);
    $school = (string) Str::uuid7();
    $payload = $eventName === 'aicore.crisis.detected'
        ? ['student_id' => (string) Str::uuid7(), 'crisis_event_id' => (string) Str::uuid7()]
        : ['report_id' => (string) Str::uuid7(), 'trigger_source' => 'manual_report_danger'];
    $event = new EventEnvelopeData((string) Str::uuid7(), $eventName, 1, new DateTimeImmutable, $school, ['type' => 'system', 'id' => null], $payload);
    $category = $eventName === 'aicore.crisis.detected' ? 'crisis' : 'moderation_crisis';
    $operation = fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($event, $category): ?DeferredIntent {
        // Prepared guards are invoked explicitly here; the live listener remains unchanged until cutover.
        app(EmitterOwnership::class)->assertEvent($event, $category);

        return app(RouteDomainEventListener::class)->handle($event);
    });
    if ($allowed) {
        expect($operation())->toBeInstanceOf(DeferredIntent::class);
    } else {
        expect($operation)->toThrow(LogicException::class);
    }
})->with([
    ['aicore.crisis.detected', 'AiCore', true], ['aicore.crisis.detected', 'Billing', false],
    ['aicore.crisis.detected', 'Contingent', false],
    ['moderation.crisis.manual_required', 'Moderation', true], ['moderation.crisis.manual_required', 'Journal', false],
]);
