<?php

declare(strict_types=1);

use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

$root = dirname(__DIR__, 4);
foreach (['APP_ENV' => 'testing', 'DB_DATABASE' => 'edufy_test', 'DB_URL' => '', 'FILESYSTEM_DISK' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv("{$key}={$value}");
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$database = $app['db']->connection()->selectOne('SELECT current_database() AS name')->name;
if ($app->environment() !== 'testing' || ! preg_match('/^[a-z0-9_]+_test$/D', $database)) {
    throw new RuntimeException('Concurrent test requires an actual *_test database.');
}

/** @param Application $app */
function bindMembershipConcurrencyPorts($app, string $leaderId): void
{
    $app->instance(ClubLeadership::class, new readonly class($leaderId) implements ClubLeadership
    {
        public function __construct(private string $leaderId) {}

        public function canLead(string $userId, string $clubId): bool
        {
            return $userId === $this->leaderId;
        }
    });
    $app->instance(SettingsPort::class, new readonly class implements SettingsPort
    {
        public function resolve(string $key, array $scopeIds = []): mixed
        {
            return false;
        }

        public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
        {
            throw new LogicException('Stub SettingsPort');
        }

        public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
        {
            throw new LogicException('Stub SettingsPort');
        }

        public function resolveMany(array $keys, array $scopeIds = []): array
        {
            return array_fill_keys($keys, false);
        }

        public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
        {
            return [];
        }

        public function registerScope(string $level, callable $authorize): void {}

        public function registerParents(string $level, callable $parents): void {}
    });
}

if (($argv[1] ?? '') === 'worker') {
    bindMembershipConcurrencyPorts($app, $argv[4]);
    $result = app(TenantContext::class)->runPlatform(operation: function () use ($argv): array {
        try {
            app(ClubMembershipService::class)->activate(membershipId: $argv[2], actorId: $argv[3]);

            return ['status' => 'activated'];
        } catch (Throwable $throwable) {
            return ['status' => 'rejected', 'message' => $throwable->getMessage()];
        }
    });
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;

    exit(0);
}

bindMembershipConcurrencyPorts($app, '00000000-0000-4000-8000-000000000000');
$fixture = app(TenantContext::class)->runPlatform(operation: function (): array {
    $club = Club::factory()->create(['capacity' => 1]);
    $leader = User::factory()->create();
    $studentA = User::factory()->create();
    $studentB = User::factory()->create();
    $parentA = User::factory()->create();
    $parentB = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parentA->id, 'student_id' => $studentA->id]);
    ParentLink::query()->create(['parent_id' => $parentB->id, 'student_id' => $studentB->id]);
    bindMembershipConcurrencyPorts(app(), $leader->id);
    $service = app(ClubMembershipService::class);
    $membershipA = $service->request(clubId: $club->id, studentId: $studentA->id, createdBy: $parentA->id);
    $membershipB = $service->request(clubId: $club->id, studentId: $studentB->id, createdBy: $parentB->id);

    return [
        'club_id' => $club->id,
        'leader_id' => $leader->id,
        'membership_a' => $membershipA,
        'membership_b' => $membershipB,
    ];
});

$workers = [];
try {
    foreach ([['membership_a', 'edufy-club-capacity-a'], ['membership_b', 'edufy-club-capacity-b']] as [$key, $appName]) {
        $pipes = [];
        $membershipId = $fixture[$key];
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $membershipId, $fixture['leader_id'], $fixture['leader_id']],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
        );
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start independent worker.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $pipes, $appName];
    }
    $results = [];
    foreach ($workers as [$process, $pipes, $appName]) {
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException("Worker {$appName} failed: ".$error.$output);
        }
        if ($output === '') {
            throw new RuntimeException("Worker {$appName} produced no JSON.");
        }
        try {
            $results[] = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Worker {$appName} returned invalid JSON: ".$output.$error, previous: $exception);
        }
    }
} finally {
    foreach ($workers as [$process, $pipes]) {
        if (is_resource($process)) {
            proc_terminate($process);
        }
    }
}

$activated = array_values(array_filter($results, fn (array $row): bool => ($row['status'] ?? '') === 'activated'));
$rejected = array_values(array_filter($results, fn (array $row): bool => ($row['status'] ?? '') === 'rejected'));
if (count($activated) !== 1 || count($rejected) !== 1) {
    throw new RuntimeException('Expected exactly one activation and one rejection, got: '.json_encode($results, JSON_THROW_ON_ERROR));
}

app(TenantContext::class)->runPlatform(operation: function () use ($fixture): void {
    $activeCount = ClubMember::query()->where('club_id', $fixture['club_id'])->where('status', 'active')->count();
    if ($activeCount !== 1) {
        throw new RuntimeException("Active membership count must be 1, got {$activeCount}.");
    }
    $pendingCount = ClubMember::query()->where('club_id', $fixture['club_id'])->where('status', 'pending')->count();
    if ($pendingCount !== 1) {
        throw new RuntimeException("Pending membership count must be 1, got {$pendingCount}.");
    }
});

echo json_encode(['status' => 'pass', 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
