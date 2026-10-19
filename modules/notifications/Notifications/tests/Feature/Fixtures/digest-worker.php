<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Notifications\Application\Digest\DigestJob;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationData;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 6);
require $root.'/tests/bootstrap.php';
/** @var Application $app */
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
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

        public function notify(string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId = null): NotificationData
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

        public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory|CategoryKey $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void {}
    });
}
$count = app(DigestJob::class)->run(now()->toDateTimeImmutable());
echo json_encode(['count' => $count], JSON_THROW_ON_ERROR);
