<?php

declare(strict_types=1);

namespace Files\Tests\Fixtures;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/** Only the upload-recovery tests load this clock/fault fixture into a real Files HTTP process. */
final class UploadRecoveryProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new RuntimeException('Contingent export recovery fixture requires testing.');
        }
        if ($clock = getenv('EDUFY_CONTINGENT_EXPORT_TEST_CLOCK')) {
            Carbon::setTestNow($clock);
            CarbonImmutable::setTestNow($clock);
        }
        if (getenv('EDUFY_CONTINGENT_EXPORT_TEST_KILL_AFTER_FILE_COMMIT') === '1') {
            File::created(function (): void {
                DB::afterCommit(function (): void {
                    // The immutable File committed, but the HTTP byte acceptance reply has not returned.
                    posix_kill(getmypid(), SIGKILL);
                    throw new RuntimeException('SIGKILL fixture failed.');
                });
            });
        }
    }
}

return [...require dirname(__DIR__, 5).'/apps/files/bootstrap/providers.php', UploadRecoveryProvider::class];
