<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Platform\Application\Lifecycle\TranscriptCleanupGrants;
use RuntimeException;

/** Deployment operator surface; the output file is a credential, stdout is metadata only. */
final class TranscriptCleanupGrantCommand extends Command
{
    protected $signature = 'transcript-cleanup:grant {school} {manifest} {credential-file}';

    protected $description = 'Issue an exact short-lived technical-copy cleanup grant; no content/key/backup access';

    public function handle(TenantContext $tenant, TranscriptCleanupGrants $grants): int
    {
        $school = $this->argument('school');
        $manifest = $this->argument('manifest');
        $destination = $this->argument('credential-file');

        if (! is_string($school) || ! Str::isUuid($school) || ! is_string($manifest) || is_link($manifest)
            || ! is_file($manifest) || filesize($manifest) > 1048576 || ! is_string($destination)) {
            throw new RuntimeException('Exact school, regular bounded manifest and new credential file required.');
        }
        $job = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($job)) {
            throw new RuntimeException('Job manifest must be an object.');
        }
        $mask = umask(0077);

        try {
            $file = fopen($destination, 'x');
        } finally {
            umask($mask);
        }

        if ($file === false) {
            throw new RuntimeException('Credential destination must not already exist.');
        }

        try {
            $grant = $tenant->runFor(new TenantKey('school', $school), fn (): array => $grants->issue($job));
            $bytes = json_encode($grant, JSON_THROW_ON_ERROR)."\n";

            if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                $tenant->runFor(new TenantKey('school', $school), fn () => $grants->revoke($grant['id']));

                throw new RuntimeException('Credential delivery failed; the grant was revoked.');
            }
            unset($grant['token']);
            $this->line(json_encode($grant, JSON_THROW_ON_ERROR));
        } finally {
            fclose($file);
        }

        return self::SUCCESS;
    }
}
