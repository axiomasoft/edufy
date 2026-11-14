<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Detectors;

use FilesystemIterator;
use Notifications\Infrastructure\Composition\NotificationsAdmission;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class DigestFlagWriterDetector
{
    /** @return list<string> */
    public function violatingFiles(?string $modulesRoot = null): array
    {
        NotificationsAdmission::require('notifications.detectors.source_audit');
        $modulesRoot ??= is_dir(base_path('modules')) ? base_path('modules') : dirname(base_path(), 2).'/modules';
        if (! is_dir($modulesRoot)) {
            throw new RuntimeException('modules directory is missing; digest writer audit cannot pass.');
        }
        $root = rtrim($modulesRoot, DIRECTORY_SEPARATOR);
        $scanned = 0;
        $violations = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            if (! str_contains($relative, '/src/')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if ($source === false) {
                throw new RuntimeException('Unreadable module source: '.$relative);
            }
            $scanned++;
            if (preg_match('/delivered_in_digest.*true/', $source) === 1
                && ! str_ends_with($relative, 'Application/Digest/DigestJob.php') && ! str_contains($relative, '/Detectors/')) {
                $violations[] = 'modules/'.$relative;
            }
        }
        if ($scanned === 0) {
            throw new RuntimeException('Empty module source audit cannot pass.');
        }
        sort($violations);

        return $violations;
    }
}
