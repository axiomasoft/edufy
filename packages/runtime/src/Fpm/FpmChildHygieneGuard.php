<?php

declare(strict_types=1);

namespace Edufy\Runtime\Fpm;

use RuntimeException;

/**
 * Per-request PHP-FPM child hygiene guard detecting cwd/umask drift and stale temp state.
 */
final class FpmChildHygieneGuard
{
    private ?string $baselineCwd = null;

    private ?int $baselineUmask = null;

    public function snapshotBaseline(): void
    {
        $cwd = getcwd();
        $this->baselineCwd = $cwd === false ? null : $cwd;
        $this->baselineUmask = umask();
    }

    public function verifyClean(): void
    {
        if ($this->baselineCwd !== null) {
            $currentCwd = getcwd();
            if ($currentCwd !== $this->baselineCwd) {
                throw new RuntimeException(sprintf('FPM child cwd drift detected: expected "%s", got "%s".', $this->baselineCwd, (string) $currentCwd));
            }
        }
        if ($this->baselineUmask !== null) {
            $currentUmask = umask();
            if ($currentUmask !== $this->baselineUmask) {
                umask($this->baselineUmask);
                throw new RuntimeException(sprintf('FPM child umask drift detected: expected %o, got %o.', $this->baselineUmask, $currentUmask));
            }
        }
    }
}
