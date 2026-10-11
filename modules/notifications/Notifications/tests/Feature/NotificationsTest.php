<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationPreference;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 5).'/tests/Support/NotificationFixtures.php';

uses(RefreshDatabase::class);

it('rejects a disabled crisis in-app preference in PostgreSQL', function (): void {
    $user = User::factory()->create();

    expect(fn (): bool => DB::table('ntf_preferences')->insert([
        'id' => (string) str()->uuid(),
        'user_id' => $user->id,
        'category' => NotificationCategory::Crisis->value,
        'channel' => NotificationChannel::InApp->value,
        'is_enabled' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('delivers crisis in-app immediately despite daily digest and disabled preferences', function (): void {
    $school = School::factory()->create();
    $user = User::factory()->create();
    $tenant = app(TenantContext::class);
    $delivered = [];

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($user, $school, &$delivered, $tenant): void {
        foreach ([NotificationChannel::Push, NotificationChannel::Email, NotificationChannel::Sms] as $channel) {
            NotificationPreference::query()->create([
                'user_id' => $user->id,
                'category' => NotificationCategory::Crisis,
                'channel' => $channel,
                'is_enabled' => false,
            ]);
        }

        $action = notificationAction(
            tenant: $tenant,
            settings: notificationSettings(
                allowlist: [NotificationCategory::Crisis->value => [NotificationChannel::InApp->value]],
                digestMode: 'daily_digest',
            ),
            audit: notificationAudit(),
            producerModule: 'aicore',
            drivers: [NotificationChannel::InApp->value => notificationDriver(NotificationChannel::InApp, $delivered)],
        );

        $notification = $action->notify(
            recipientId: $user->id,
            category: NotificationCategory::Crisis,
            payload: ['student_id' => (string) str()->uuid()],
            schoolId: $school->id,
        );

        expect($notification->deliveredInDigest)->toBeFalse();
    });

    expect($delivered)->toBe([NotificationChannel::InApp->value]);
});

it('does not expose a cross-border channel for crisis notifications', function (): void {
    expect(array_column(NotificationChannel::cases(), 'value'))->not->toContain('telegram');
});

it('rejects channels outside the category allowlist and audits the refusal', function (): void {
    $school = School::factory()->create();
    $user = User::factory()->create();
    $tenant = app(TenantContext::class);
    $delivered = [];
    $audit = notificationAudit();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($user, $school, &$delivered, $tenant, $audit): void {
        $action = notificationAction(
            tenant: $tenant,
            settings: notificationSettings(
                allowlist: [NotificationCategory::Grades->value => [NotificationChannel::InApp->value]],
                digestMode: 'realtime',
            ),
            audit: $audit,
            drivers: [NotificationChannel::InApp->value => notificationDriver(NotificationChannel::InApp, $delivered)],
        );

        $action->notify(
            recipientId: $user->id,
            category: NotificationCategory::Grades,
            payload: ['mark' => 5],
            schoolId: $school->id,
        );
    });

    expect($delivered)->toBe([NotificationChannel::InApp->value]);
    expect($audit->records)->toHaveCount(3);
    expect($audit->records[0]->action)->toBe('notifications.channel_rejected');
});

it('scopes notification reads to the current school', function (): void {
    $firstSchool = School::factory()->create();
    $secondSchool = School::factory()->create();
    $user = User::factory()->create();
    $tenant = app(TenantContext::class);

    $tenant->runFor(new TenantKey('school', $firstSchool->id), function () use ($firstSchool, $user): void {
        Notification::query()->create([
            'type' => NotificationCategory::Grades->value,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => [],
            'category' => NotificationCategory::Grades,
            'school_id' => $firstSchool->id,
        ]);
    });
    $tenant->runFor(new TenantKey('school', $secondSchool->id), function () use ($secondSchool, $user): void {
        Notification::query()->create([
            'type' => NotificationCategory::Grades->value,
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => [],
            'category' => NotificationCategory::Grades,
            'school_id' => $secondSchool->id,
        ]);
    });

    $tenant->runFor(new TenantKey('school', $firstSchool->id), function (): void {
        expect(Notification::query()->count())->toBe(1);
    });
});

it('relays a durable digest intent once and stores the driver acknowledgement', function (): void {
    $school = School::factory()->create();
    $user = User::factory()->create();
    $tenant = app(TenantContext::class);
    $delivered = [];

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant, $user, &$delivered): void {
        $source = Notification::query()->create(['type' => 'grades', 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
            'data' => [], 'category' => NotificationCategory::Grades, 'school_id' => $school->id]);
        $digest = Notification::query()->create([
            'type' => 'notifications.digest', 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
            'data' => ['digest' => true, 'notification_ids' => [$source->id]], 'category' => NotificationCategory::Grades, 'school_id' => $school->id,
            'delivered_in_digest' => true,
        ]);
        $action = notificationAction(
            tenant: $tenant,
            settings: notificationSettings(allowlist: ['grades' => ['inapp']], digestMode: 'daily_digest'),
            audit: notificationAudit(),
            drivers: [NotificationChannel::InApp->value => notificationDriver(NotificationChannel::InApp, $delivered)],
        );
        $windowStart = now()->subDay()->toDateTimeImmutable();
        $windowEnd = now()->subMinute()->toDateTimeImmutable();

        expect($action->enqueueDigest(recipientId: $user->id, schoolId: $school->id, notificationId: $digest->id, notificationCreatedAt: $digest->created_at->toDateTimeImmutable(), windowStartsAt: $windowStart, windowEndsAt: $windowEnd, channels: [NotificationChannel::InApp]))->toBe(1);
        expect($action->sweepDigestIntents())->toBe(1)
            ->and($action->sweepDigestIntents())->toBe(0)
            ->and(NotificationDeliveryIntent::query()->sole()->status)->toBe('delivered')
            ->and(NotificationDeliveryIntent::query()->sole()->driver_ack)->toStartWith('ack:')
            ->and($delivered)->toBe([NotificationChannel::InApp->value]);
    });
});
