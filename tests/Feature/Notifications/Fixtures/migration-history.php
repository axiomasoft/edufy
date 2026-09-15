<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Notifications\Domain\Models\Notification;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Platform\Contracts\TenantContext;

$root = dirname(__DIR__, 4);
require $root.'/tests/bootstrap.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::selectOne('SELECT current_database() AS name')->name;
$storage = realpath(config('filesystems.disks.testing.root'));
if ($db !== 'edufy_test' || ! $app->environment('testing') || is_file($root.'/bootstrap/cache/config.php')
    || config('filesystems.default') !== 'testing' || $storage !== realpath(storage_path('framework/testing'))
    || $storage === realpath(storage_path('app/private')) || $storage === realpath(storage_path('app/public'))) {
    throw new LogicException('Migration fixture требует edufy_test/testing и отдельный testing storage.');
}
$receipt = storage_path('framework/testing/p167-migration-history.json');
$result = app(TenantContext::class)->runPlatform(operation: function () use ($receipt): array {
    if (($GLOBALS['argv'][1] ?? '') === 'seed') {
        $user = User::factory()->create();
        $notification = Notification::query()->create(['type' => 'notifications.digest', 'notifiable_type' => User::class,
            'notifiable_id' => $user->id, 'data' => ['digest' => true], 'category' => 'grades', 'school_id' => null]);
        $intent = NotificationDeliveryIntent::query()->create(['recipient_id' => $user->id, 'notification_id' => $notification->id,
            'notification_created_at' => $notification->created_at, 'school_id' => null, 'school_key' => 'platform', 'channel' => 'inapp',
            'window_starts_at' => now()->subDay(), 'window_ends_at' => now(), 'due_at' => now(), 'status' => 'delivered',
            'attempts' => 3, 'driver_ack' => 'historical-ack', 'delivered_at' => now()]);
        $snapshot = ['id' => $intent->id, 'notification_id' => $notification->id, 'notification_created_at' => $intent->notification_created_at->format(DATE_ATOM),
            'recipient_id' => $user->id, 'attempts' => 3, 'driver_ack' => 'historical-ack', 'status' => 'delivered'];
        file_put_contents($receipt, json_encode($snapshot, JSON_THROW_ON_ERROR));

        return $snapshot;
    }
    $expected = json_decode(file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
    $intent = NotificationDeliveryIntent::query()->whereKey($expected['id'])->sole();
    foreach ($expected as $key => $value) {
        $actual = $key === 'notification_created_at' ? $intent->$key->format(DATE_ATOM) : $intent->$key;
        if ($actual !== $value) {
            throw new LogicException('Historical intent drift: '.$key);
        }
    }

    return ['history_unchanged' => true, 'rows' => NotificationDeliveryIntent::query()->count()];
});
echo json_encode(['database' => $db, 'environment' => $app->environment(), 'disk' => config('filesystems.default'),
    'realpath' => $storage, 'config_cached' => false, 'result' => $result], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
