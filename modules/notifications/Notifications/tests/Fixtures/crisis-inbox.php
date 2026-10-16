<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Notifications\Application\Crisis\DeliverCrisisInbox;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('notifications');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'configure') {
    DB::table('ntf_categories')->insertOrIgnore(['id' => (string) Str::uuid7(), 'key' => 'crisis', 'owner_module' => 'aicore',
        'is_crisis_floor' => true, 'default_enabled' => true, 'allowed_channels' => json_encode(['inapp']),
        'description' => 'Native test crisis floor', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), function () use ($input): void {
        foreach ($input['parents'] as $parent) {
            foreach ([NotificationChannel::Push, NotificationChannel::Email, NotificationChannel::Sms] as $channel) {
                NotificationPreference::query()->updateOrCreate(['user_id' => $parent, 'category' => NotificationCategory::Crisis,
                    'channel' => $channel], ['is_enabled' => false]);
            }
        }
    });
    echo json_encode(['configured' => true], JSON_THROW_ON_ERROR);
} elseif ($input['action'] === 'deliver') {
    $received = app(Relay::class)->consumeLocal('notify.route_event', 20);
    $result = app(DeliverCrisisInbox::class)->execute();
    $published = app(Relay::class)->publishPending();
    $parents = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), fn () => Notification::query()
        ->where('category', NotificationCategory::Crisis)->orderBy('notifiable_id')->pluck('notifiable_id')->all());
    echo json_encode(['received' => $received, 'delivery' => $result, 'published' => $published, 'parents' => $parents,
        'login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('Unknown Notifications fixture action.');
}
