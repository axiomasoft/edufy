<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Notifications\Application\Categories\ModuleIdentity;
use Notifications\Application\ResolvePreferences;
use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Policy\ChannelAllowlist;

require_once dirname(__DIR__, 5).'/tests/Support/NotificationFixtures.php';

uses(RefreshDatabase::class);

it('registers an owner module category without extending the compatibility enum and emits it', function (): void {
    expect(NotificationCategory::tryFrom('marketplace'))->toBeNull()
        ->and(NotificationCategoryRecord::query()->where('key', 'marketplace')->sole()->owner_module)->toBe('marketplace');
    $user = User::factory()->create();
    $delivered = [];
    app(TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($user, &$delivered): void {
        $bus = notificationAction(tenant: app(TenantContext::class), settings: notificationSettings(allowlist: ['marketplace' => ['inapp']], digestMode: 'realtime'), audit: notificationAudit(), drivers: ['inapp' => notificationDriver(NotificationChannel::InApp, $delivered)], producerModule: 'marketplace');
        $data = $bus->notify(recipientId: $user->id, category: new CategoryKey('marketplace'), payload: []);
        expect($data->category)->toBe('marketplace')
            ->and(Notification::query()->sole()->category)->toBeInstanceOf(CategoryKey::class);
    });
    expect($delivered)->toBe(['inapp']);
});

it('rejects wrong owners and unknown or inactive categories before creating notification or parent intent', function (): void {
    $user = User::factory()->create();
    $delivered = [];
    NotificationCategoryRecord::query()->where('key', 'marketplace')->update(['is_active' => false]);
    app(TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($user, &$delivered): void {
        $bus = notificationAction(tenant: app(TenantContext::class), settings: notificationSettings(allowlist: ['government' => ['inapp']], digestMode: 'realtime'), audit: notificationAudit(), drivers: ['inapp' => notificationDriver(NotificationChannel::InApp, $delivered)], producerModule: 'marketplace');
        foreach (['government', 'missing_category', 'marketplace'] as $key) {
            expect(fn () => $bus->notify(recipientId: $user->id, category: new CategoryKey($key), payload: []))->toThrow(LogicException::class);
            expect(fn () => $bus->deferParentNotification(parentId: $user->id, schoolId: (string) str()->uuid(), category: new CategoryKey($key), payload: ['event_id' => (string) str()->uuid()], dueAt: now()->toDateTimeImmutable(), visibility: 'mark', entityId: (string) str()->uuid()))->toThrow(LogicException::class);
        }
        expect(Notification::query()->count())->toBe(0)->and(NotificationDeliveryIntent::query()->count())->toBe(0);
    });
    expect($delivered)->toBe([]);
});

it('rejects a producer without an owned class and a registration from unowned code', function (): void {
    expect(fn () => app(ModuleIdentity::class)->caller())->toThrow(LogicException::class);
    expect(fn () => app(CategoryRegistry::class)->register(definition: new CategoryDefinition(key: new CategoryKey('unowned'), allowedChannels: [NotificationChannel::InApp], description: 'unowned')))->toThrow(LogicException::class);
});

it('rejects preference keys absent from the registry through a foreign key', function (): void {
    $user = User::factory()->create();
    expect(fn () => NotificationPreference::query()->create(['user_id' => $user->id, 'category' => new CategoryKey('missing_category'), 'channel' => NotificationChannel::InApp, 'is_enabled' => true]))->toThrow(QueryException::class);
});

it('uses registry defaults and channels for dynamic categories and honors explicit school policy', function (): void {
    $user = User::factory()->create();
    NotificationCategoryRecord::query()->where('key', 'marketplace')->update(['default_enabled' => false, 'allowed_channels' => ['inapp', 'email']]);
    $category = new CategoryKey('marketplace');
    expect(app(ResolvePreferences::class)->resolve(recipientId: $user->id, category: $category))->toBe([]);
    NotificationPreference::query()->create(['user_id' => $user->id, 'category' => $category, 'channel' => NotificationChannel::Email, 'is_enabled' => true]);
    expect(app(ResolvePreferences::class)->resolve(recipientId: $user->id, category: $category))->toBe([NotificationChannel::Email]);
    $policy = new ChannelAllowlist(settings: notificationSettings(allowlist: ['marketplace' => ['inapp']], digestMode: 'realtime'));
    expect($policy->allows(category: $category, channel: NotificationChannel::Email, schoolId: null))->toBeFalse()
        ->and($policy->allows(category: $category, channel: NotificationChannel::Push, schoolId: null))->toBeFalse();
});

it('protects a dynamic crisis floor in preferences and policy and delivers it outside the digest', function (): void {
    $user = User::factory()->create();
    NotificationCategoryRecord::query()->where('key', 'marketplace')->update(['is_crisis_floor' => true, 'allowed_channels' => ['inapp']]);
    $category = new CategoryKey('marketplace');
    $connection = DB::connection();
    $connection->beginTransaction();
    try {
        expect(fn () => NotificationPreference::query()->create(['user_id' => $user->id, 'category' => $category, 'channel' => NotificationChannel::InApp, 'is_enabled' => false]))->toThrow(QueryException::class);
    } finally {
        $connection->rollBack();
    }
    $delivered = [];
    app(TenantContext::class)->runFor(TenantKey::platform(), operation: function () use ($user, $category, &$delivered): void {
        $bus = notificationAction(tenant: app(TenantContext::class), settings: notificationSettings(allowlist: ['marketplace' => []], digestMode: 'daily_digest'), audit: notificationAudit(), drivers: ['inapp' => notificationDriver(NotificationChannel::InApp, $delivered)], producerModule: 'marketplace');
        $bus->notify(recipientId: $user->id, category: $category, payload: []);
    });
    expect($delivered)->toBe(['inapp']);
});

it('prevents deactivation or removal of inapp from an established crisis floor', function (array $change): void {
    NotificationCategoryRecord::query()->where('key', 'marketplace')->update(['is_crisis_floor' => true]);
    expect(fn () => NotificationCategoryRecord::query()->where('key', 'marketplace')->update($change))->toThrow(QueryException::class);
})->with([
    'deactivate' => [['is_active' => false]],
    'remove inapp' => [['allowed_channels' => ['email']]],
    'remove floor' => [['is_crisis_floor' => false]],
]);
