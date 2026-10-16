<?php

declare(strict_types=1);

namespace Files\Tests\Fixtures;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Files\Contracts\ScanScheduler;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/** Only the upload-recovery tests load this clock/fault fixture into a real Files HTTP process. */
final class UploadRecoveryProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new RuntimeException('F11 recovery fixture requires testing.');
        }
        if ($clock = getenv('EDUFY_F11_CLOCK')) {
            Carbon::setTestNow($clock);
            CarbonImmutable::setTestNow($clock);
        }
        if (getenv('EDUFY_F11_KILL_BEFORE_ENQUEUE') === '1') {
            $this->app->bind(ScanScheduler::class, fn () => new class implements ScanScheduler
            {
                public function schedule(string $fileVersionId, ?string $schoolId): void
                {
                    // AcceptBytes committed the immutable File, but no queue dispatch has happened yet.
                    posix_kill(getmypid(), SIGKILL);
                    throw new RuntimeException('SIGKILL fixture failed.');
                }
            });
        }
    }
}

return [...require dirname(__DIR__, 5).'/apps/files/bootstrap/providers.php', UploadRecoveryProvider::class];
