<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Government\Application\Ministry\MinistrySchoolDashboardReader;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Jobs\DailyGenerationLeaseLost;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;

require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
$app = ServiceWorker::boot();
$fixture = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$slot = $argv[2];
// Boot proves run resource isolation with the runner's owner, then connect through the actual owner runtime LOGIN.
config(['database.connections.pgsql.username' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
    'database.connections.pgsql.password' => getenv('EDUFY_TEST_OWNER_PASSWORD')]);
DB::purge('pgsql');
$login = DB::selectOne('SELECT session_user AS login, current_user AS role')->login;
if ($login !== 'government_runtime') {
    throw new LogicException('Daily worker requires the owning runtime LOGIN.');
}
DB::select('SELECT set_config(?, ?, false)', ['application_name', 'edufy-daily-'.$slot]);
$event = static function (array $data) use ($fixture, $slot): void {
    file_put_contents($fixture['barrier'].'/'.$slot.'.events', json_encode($data, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
};
$pause = static function (string $phase) use ($fixture, $slot, $event): void {
    if (DB::transactionLevel() !== 0 && $phase !== 'publication-transaction') {
        throw new LogicException('Directory/facts IO must happen outside SQL locks.');
    }
    $event(['phase' => $phase]);
    if (($fixture['pause'] ?? null) !== $phase) {
        return;
    }
    touch($fixture['barrier'].'/'.$slot.'.paused');
    $until = microtime(true) + 20;
    while (! is_file($fixture['barrier'].'/'.$slot.'.release')) {
        if (microtime(true) > $until) {
            throw new RuntimeException('Daily worker barrier timeout.');
        }
        usleep(10_000);
    }
    if ($fixture['fail'] ?? false) {
        throw new RuntimeException('Old daily facts failed after takeover.');
    }
};
if (($fixture['pause'] ?? null) === 'publication-transaction') {
    DB::listen(static function ($query) use ($pause): void {
        if (str_starts_with($query->sql, 'update "gov_projection_generations"') && str_contains($query->sql, '"published_at"')) {
            $pause('publication-transaction');
        }
    });
}
if (($fixture['pause'] ?? null) === 'publication-committed') {
    $initialHead = DB::table('gov_projection_publications')->where('kind', 'daily_stats')->value('generation_id');
    DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, static function () use ($pause, $initialHead): void {
        if (DB::transactionLevel() === 0 && DB::table('gov_projection_publications')->where('kind', 'daily_stats')->value('generation_id') !== $initialHead) {
            $pause('publication-committed');
        }
    });
}
if (isset($fixture['read'])) {
    $app->instance(MinistryAuthorization::class, new class implements MinistryAuthorization
    {
        public function grants(string $userId, string $panelId, string $permission): bool
        {
            return true;
        }

        public function isPlatformAdmin(string $userId): bool
        {
            return false;
        }

        public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed
        {
            return $operation();
        }
    });
    DB::listen(static function ($query) use ($pause): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '"gov_projection_publications"')) {
            $pause('reader-head');
        }
    });
    $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
    $dashboard = app(MinistrySchoolDashboardReader::class)->read($actor, $fixture['read']['ministry'], $fixture['read']['school']);
    echo json_encode(['login' => $login, 'dashboard' => $dashboard], JSON_THROW_ON_ERROR);
    exit(0);
}
$app->instance(LifecycleSchoolDirectory::class, new class($fixture, $pause) implements LifecycleSchoolDirectory
{
    public function __construct(private array $fixture, private Closure $pause) {}

    public function schoolIds(): iterable
    {
        ($this->pause)('directory');
        foreach ($this->fixture['schools'] as $index => $school) {
            yield $school;
            if ($index === 0) {
                ($this->pause)('directory:partial');
            }
        }
    }
});
// Test-only barrier after the empty snapshot/claim commits, before the production finalize transaction.
if (($fixture['pause'] ?? null) === 'finalize') {
    DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, static function () use ($pause): void {
        if (DB::transactionLevel() === 0 && DB::table('gov_projection_generations')->where('status', 'building')->value('school_ids_snapshot') === '[]') {
            $pause('finalize');
        }
    });
}
$app->instance(SettingsPort::class, new class implements SettingsPort
{
    public function resolve(string $key, array $scopeIds = []): mixed
    {
        return $key === 'gov.aggregate_suppression_k' ? 5 : null;
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        throw new LogicException('Not used.');
    }

    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        throw new LogicException('Not used.');
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new LogicException('Not used.');
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new LogicException('Not used.');
    }

    public function registerScope(string $level, callable $authorize): void {}

    public function registerParents(string $level, callable $parents): void {}
});
$app->instance(GovernmentSchoolFacts::class, new class($fixture, $pause) implements GovernmentSchoolFacts
{
    public function __construct(private array $fixture, private Closure $pause) {}

    public function dailyFacts(string $schoolId, string $day): array
    {
        ($this->pause)('facts:'.$schoolId.':'.$day);

        return ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => 8, 'students_active_by_class' => [],
            'classes_count' => 1, 'staff_active_count' => $this->fixture['staff'] ?? 4,
            'source_provenance' => ['completeness' => 'complete', 'revision' => 'source-r1', 'as_of' => $day, 'generation' => 1]];
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        return null;
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        throw new LogicException('Not used.');
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        throw new LogicException('Not used.');
    }

    public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        throw new LogicException('Not used.');
    }

    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        throw new LogicException('Not used.');
    }
});
$event(['login' => $login]);
touch($fixture['barrier'].'/'.$slot.'.ready');
try {
    $count = app(RebuildMinistryStatsDailyJob::class)->run(new DateTimeImmutable('2026-10-12 03:00:00 UTC'),
        IncrementalWindow::backfill(new DateTimeImmutable($fixture['from'] ?? '2026-10-10'), new DateTimeImmutable('2026-10-10')));
    echo json_encode(['login' => $login, 'count' => $count], JSON_THROW_ON_ERROR);
} catch (DailyGenerationLeaseLost $e) {
    echo json_encode(['login' => $login, 'lost' => true], JSON_THROW_ON_ERROR);
} catch (RuntimeException $e) {
    if (! ($fixture['fail'] ?? false) || $e->getMessage() !== 'Old daily facts failed after takeover.') {
        throw $e;
    }
    echo json_encode(['login' => $login, 'old_error' => true], JSON_THROW_ON_ERROR);
}
