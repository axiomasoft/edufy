<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Detectors;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

final readonly class DigestFlagWriterDetector
{
    /** @return list<string> */
    public function violatingFiles(): array
    {
        NotificationsAdmission::require('notifications.detectors.source_audit');
        $allowed = 'Notifications/src/Application/Digest/DigestJob.php';
        $command = 'grep -rl "delivered_in_digest.*true" Modules --include="*.php" | grep -v "Application/Digest/DigestJob.php" | grep -v "/Detectors/" || true';
        $output = trim((string) shell_exec($command));

        return $output === '' ? [] : array_values(array_filter(explode("\n", $output)));
    }
}
