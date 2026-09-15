<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Notifications\Application\Digest\DigestJob;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationData;
use Notifications\Domain\Enums\NotificationCategory;

$root = dirname(__DIR__, 4);
require $root.'/tests/bootstrap.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = DB::selectOne('SELECT current_database() AS name')->name;
$storage = realpath(config('filesystems.disks.testing.root'));
if ($database !== 'edufy_test' || ! $app->environment('testing') || is_file($root.'/bootstrap/cache/config.php')
    || config('filesystems.default') !== 'testing' || $storage !== realpath(storage_path('framework/testing'))) {
    throw new LogicException('Digest worker требует edufy_test/testing и отдельный testing storage.');
}
$fixture = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$role = $argv[2];
DB::statement("SET application_name = 'edufy-digest-{$role}'");
CarbonImmutable::setTestNow(CarbonImmutable::parse($fixture['now']));
Carbon::setTestNow(CarbonImmutable::parse($fixture['now']));
if ($role === 'first') {
    $inner = app(NotificationBus::class);
    $app->instance(NotificationBus::class, new class($inner, $fixture['barrier']) implements NotificationBus
    {
        public function __construct(private NotificationBus $inner, private string $barrier) {}

        public function notify(string $recipientId, NotificationCategory $category, array $payload, ?string $schoolId = null): NotificationData
        {
            return $this->inner->notify($recipientId, $category, $payload, $schoolId);
        }

        public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, DateTimeImmutable $notificationCreatedAt, DateTimeImmutable $windowStartsAt, DateTimeImmutable $windowEndsAt, array $channels): int
        {
            $result = $this->inner->enqueueDigest($recipientId, $schoolId, $notificationId, $notificationCreatedAt, $windowStartsAt, $windowEndsAt, $channels);
            touch($this->barrier.'.ready');
            $until = microtime(true) + 15;
            while (! is_file($this->barrier.'.release')) {
                if (microtime(true) > $until) {
                    throw new LogicException('Digest commit barrier timeout.');
                }
                usleep(20_000);
            }

            return $result;
        }

        public function sweepDigestIntents(int $limit = 100): int
        {
            return $this->inner->sweepDigestIntents($limit);
        }

        public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void {}
    });
}
$count = app(DigestJob::class)->run(now()->toDateTimeImmutable());
echo json_encode(['count' => $count], JSON_THROW_ON_ERROR);
