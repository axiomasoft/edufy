<?php

declare(strict_types=1);

use Clubs\Application\Ports\Files\ReplaceAttachments;
use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Application\Ports\School\SanctionGate;
use Clubs\Application\Ports\School\TeachingSanctionReader;
use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubStaffVerification;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 7);
require_once $root.'/tests/Support/TestResourceGuard.php';
TestResourceGuard::configure();
$expectedDatabase = TestResourceGuard::databaseName();

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== $expectedDatabase || getenv('FILESYSTEM_DISK') !== 'testing') {
    throw new LogicException('Unsafe club vetting worker environment');
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
if (! $app->environment('testing') || DB::selectOne('SELECT current_database() AS name')->name !== $expectedDatabase || config('filesystems.default') !== 'testing') {
    throw new LogicException('Unsafe club vetting worker configuration');
}

$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$role = $argv[2];
DB::select("SELECT set_config('application_name', ?, false)", ['edufy-club-vetting-'.$role]);
$app->instance(TeachingSanctionReader::class, new class implements TeachingSanctionReader
{
    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        return true;
    }
});
$app->instance(SanctionGate::class, new class implements SanctionGate
{
    public function permitsFastTrack(string $userId): bool
    {
        return true;
    }
});
$app->instance(PlatformModerationReader::class, new class($input['reviewer_id']) implements PlatformModerationReader
{
    public function __construct(private string $actor) {}

    public function canReviewClubVetting(string $userId): bool
    {
        return $userId === $this->actor;
    }

    public function actorIdsForClubVetting(): array
    {
        return [$this->actor];
    }
});

$operation = function () use ($input, $role): string {
    $process = app(ClubVettingProcess::class);
    if ($input['scenario'] === 'teacher-fire' && $role === 'first') {
        SchoolStaff::query()->whereKey($input['teacher_staff_id'])->update(['is_active' => false, 'fired_at' => now()->toDateString()]);

        return 'fired';
    }
    if ($input['scenario'] === 'replacement') {
        app(ReplaceAttachments::class)->replace(attachableType: ClubStaffVerification::class, attachableId: $input['source_id'], fileIds: [$input[$role.'_file_id']]);

        return 'replaced';
    }
    if ($input['scenario'] === 'duplicate') {
        return $process->submit(payload: ['club_id' => $input['club_id'], 'user_id' => $input['user_id']], actorId: $input['user_id']);
    }
    $revoke = in_array($input['scenario'], ['revoke-first', 'reuse-first'], true)
        && ($input['scenario'] === 'revoke-first') === ($role === 'first');
    if ($revoke) {
        return $process->fire(edge: 'club_vetting.revoke', verificationId: $input['source_id'], payload: ['review_notes' => 'Разбор: источник отозван.'], actorId: $input['reviewer_id']);
    }

    return $process->fastTrack(payload: ['club_id' => $input['club_id'], 'user_id' => $input['user_id']], actorId: $input['user_id']);
};

try {
    $result = app(TenantContext::class)->runFor(new TenantKey('school', $input['school_id']), function () use ($input, $role, $operation): string {
        if ($role !== 'first') {
            return $operation();
        }

        return DB::transaction(function () use ($input, $operation): string {
            if ($input['scenario'] === 'duplicate') {
                Club::query()->whereKey($input['club_id'])->lockForUpdate()->firstOrFail();
            } elseif ($input['scenario'] === 'teacher-fire') {
                SchoolStaff::query()->whereKey($input['teacher_staff_id'])->lockForUpdate()->firstOrFail();
            } elseif ($input['scenario'] !== 'replacement') {
                ClubStaffVerification::query()->whereKey($input['source_id'])->lockForUpdate()->firstOrFail();
            }
            $result = $operation();
            touch($input['barrier'].'.ready');
            $deadline = microtime(true) + 15;
            while (! is_file($input['barrier'].'.release')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Club vetting release barrier timeout');
                }
                usleep(20_000);
            }

            return $result;
        });
    });
    echo json_encode(['result' => 'accepted', 'value' => $result], JSON_THROW_ON_ERROR);
} catch (QueryException $error) {
    if ($error->getCode() !== '23505') {
        throw $error;
    }
    echo json_encode(['result' => 'duplicate', 'sqlstate' => $error->getCode()], JSON_THROW_ON_ERROR);
} catch (LogicException $error) {
    echo json_encode(['result' => 'denied', 'reason' => $error->getMessage()], JSON_THROW_ON_ERROR);
}
