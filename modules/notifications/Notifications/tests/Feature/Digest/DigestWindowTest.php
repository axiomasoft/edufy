<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Notifications\Application\Digest\DeterministicJitter;
use Notifications\Application\Digest\DigestJob;
use Notifications\Application\Digest\DigestWindow;
use Notifications\Application\Ports\Identity\AccountReader;
use Notifications\Application\Ports\Identity\SchoolMembershipReader;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Notifications\Application\RecipientSettings;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationData;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use SchoolOrg\Domain\Models\School;
use Tests\Support\ReadOnlySettings;

uses(RefreshDatabase::class);

it('uses a stable jitter and a bounded digest window', function (): void {
    $jitter = new DeterministicJitter;
    $userId = '00000000-0000-4000-8000-000000000001';

    expect($jitter->minutes(userId: $userId, maximum: 30))->toBe($jitter->minutes(userId: $userId, maximum: 30))
        ->and($jitter->minutes(userId: $userId, maximum: 30))->toBeGreaterThanOrEqual(0)
        ->and($jitter->minutes(userId: $userId, maximum: 30))->toBeLessThanOrEqual(30);

    $window = DigestWindow::endingAt(endsAt: new DateTimeImmutable('2026-09-14T08:00:00Z'), hours: 24);
    expect($window->startsAt->format(DATE_ATOM))->toBe('2026-09-13T08:00:00+00:00');
});

it('marks source notifications only when it atomically creates a digest', function (): void {
    $school = School::factory()->create();
    $user = User::factory()->create();
    $jitter = new DeterministicJitter;
    $minute = $jitter->minutes(userId: $user->id, maximum: 30);
    $now = new DateTimeImmutable(sprintf('2026-09-14T08:%02d:00Z', $minute));
    $settings = new class extends ReadOnlySettings
    {
        public function resolve(string $key, array $scopeIds = []): mixed
        {
            return match ($key) {
                'ntf.channel_allowlist' => ['grades' => ['inapp']],
                'ntf.digest_mode' => 'daily_digest',
                'ntf.digest_send_hour' => 8,
                'ntf.digest_send_jitter_minutes' => 30,
                'ntf.digest_window_hours' => 24,
            };
        }
    };
    $tenant = app(TenantContext::class);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $user, $now, $settings, $jitter): void {
        $source = Notification::query()->create([
            'type' => 'journal.mark.published', 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
            'data' => [], 'category' => NotificationCategory::Grades, 'school_id' => $school->id,
            'created_at' => $now->sub(new DateInterval('PT1H')), 'updated_at' => $now->sub(new DateInterval('PT1H')),
        ]);
        Notification::query()->create([
            'type' => 'crisis.alert', 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
            'data' => [], 'category' => NotificationCategory::Crisis, 'school_id' => $school->id,
        ]);

        $enqueued = [];
        $bus = new class($enqueued) implements NotificationBus
        {
            /** @var list<array<string, mixed>> */
            public array $enqueued;

            public function __construct(array &$enqueued)
            {
                $this->enqueued = &$enqueued;
            }

            public function notify(string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId = null): NotificationData
            {
                throw new LogicException('Digest must not make an external notification call in its transaction.');
            }

            public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, DateTimeImmutable $notificationCreatedAt, DateTimeImmutable $windowStartsAt, DateTimeImmutable $windowEndsAt, array $channels): int
            {
                $this->enqueued[] = compact('recipientId', 'schoolId', 'notificationId', 'notificationCreatedAt', 'windowStartsAt', 'windowEndsAt', 'channels');

                return 1;
            }

            public function sweepDigestIntents(int $limit = 100): int
            {
                return 0;
            }

            public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory|CategoryKey $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void {}
        };
        $preferences = new class implements PreferenceResolver
        {
            public function resolve(string $recipientId, NotificationCategory|CategoryKey $category): array
            {
                return [NotificationChannel::InApp];
            }
        };
        $job = new DigestJob(jitter: $jitter, tenant: app(TenantContext::class), notifications: $bus, preferences: $preferences,
            recipientSettings: new RecipientSettings(settings: $settings, tenant: app(TenantContext::class), memberships: app(SchoolMembershipReader::class)),
            accounts: app(AccountReader::class), allowlist: new ChannelAllowlist(settings: $settings), schools: app(LifecycleSchoolDirectory::class));
        expect($job->run(now: $now))->toBe(1);
        expect($source->fresh()->delivered_in_digest)->toBeTrue()
            ->and(Notification::query()->where('type', 'notifications.digest')->count())->toBe(1)
            ->and(Notification::query()->where('category', NotificationCategory::Crisis)->firstOrFail()->delivered_in_digest)->toBeFalse()
            ->and($enqueued)->toHaveCount(1)
            ->and($job->run(now: $now))->toBe(0)
            ->and(Notification::query()->where('type', 'notifications.digest')->count())->toBe(1);
    });
});
