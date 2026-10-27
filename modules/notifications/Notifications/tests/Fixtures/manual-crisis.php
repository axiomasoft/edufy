<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Crisis\DeliverManualCrisisInbox;
use Notifications\Application\Crisis\RecordManualCrisisInbox;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationPreference;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('notifications');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (($input['action'] ?? 'deliver') === 'configure') {
    app(SynchronizeCategoryCatalog::class)->synchronize();
    echo json_encode(['configured' => true], JSON_THROW_ON_ERROR);

    return;
}
// Catalog sync is a separate release step; delivery never registers categories.
$received = app(Relay::class)->consumeLocal(RecordManualCrisisInbox::CONSUMER, 20);
foreach ($input['staff'] as $staff) {
    NotificationPreference::query()->updateOrCreate(['user_id' => $staff, 'category' => RecordManualCrisisInbox::CATEGORY,
        'channel' => NotificationChannel::Email], ['is_enabled' => false]);
}
$delivery = app(DeliverManualCrisisInbox::class)->execute();
$rows = app(TenantContext::class)->runFor(new TenantKey('school', $input['school']), fn () => Notification::query()
    ->where('notifications.school_id', $input['school'])->where('category', RecordManualCrisisInbox::CATEGORY)
    ->orderBy('notifiable_id')->get(['notifiable_id', 'data'])->toArray());
echo json_encode(['received' => $received, 'delivery' => $delivery, 'rows' => $rows,
    'login' => DB::selectOne('SELECT session_user AS login')->login,
    'ai_receipts' => DB::table('carrier_outbox')->where('name', 'notifications.crisis.inbox_delivered')->count()], JSON_THROW_ON_ERROR);
