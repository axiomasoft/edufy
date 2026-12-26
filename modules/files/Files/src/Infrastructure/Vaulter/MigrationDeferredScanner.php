<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use LogicException;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Contracts\Cas\ContentScanner;

/**
 * Placeholder scanner bound only during production schema migration CLI commands
 * so artisan migrate/reset does not probe the live ClamAV daemon at boot time.
 */
final readonly class MigrationDeferredScanner implements ContentScanner
{
    public function key(): string
    {
        return 'clamav';
    }

    public function version(): string
    {
        return (string) config('vaulter-drive.scan.scanner_version', '1.5.5');
    }

    public function scan(ScanInput $input): ScanResult
    {
        throw new LogicException('Content scanning is unavailable during schema migrations.');
    }
}
