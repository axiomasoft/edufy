<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 58', function (): void {
    it('detector returns zero writers outside DigestJob on the module source tree', function (): void {
        // Detector source matches only because its command embeds the same pattern.
        expect(communicationsDigestFlagMatches())->toBe([
            'modules/notifications/Notifications/src/Application/Digest/DigestJob.php',
            'modules/notifications/Notifications/src/Infrastructure/Detectors/DigestFlagWriterDetector.php',
        ]);
    });

    it('detector returns files that set delivered_in_digest outside DigestJob', function (): void {
        $sample = 'Notification::query()->update(["delivered_in_digest" => true]);';
        $relative = 'modules/notifications/Notifications/src/Application/BadWriter.php';

        expect(communicationsDigestFlagViolation($relative, $sample))->toBe($relative)
            ->and(communicationsDigestFlagViolation(
                'modules/notifications/Notifications/src/Application/Digest/DigestJob.php',
                $sample,
            ))->toBeNull();
    });

    it('negative ritual: only DigestJob may flip delivered_in_digest to true', function (): void {
        $sample = '<?php class Bad { public function run() { Notification::query()->update(["delivered_in_digest" => true]); } }';

        expect(communicationsDigestFlagViolation('modules/notifications/Notifications/src/Application/Bad.php', $sample))
            ->toBe('modules/notifications/Notifications/src/Application/Bad.php')
            ->and(communicationsDigestFlagViolation(
                'modules/notifications/Notifications/src/Application/Bad.php',
                'Notification::query()->update(["delivered_in_digest" => false]);',
            ))->toBeNull()
            ->and(communicationsDigestFlagViolation(
                'modules/notifications/Notifications/src/Infrastructure/Detectors/DigestFlagWriterDetector.php',
                $sample,
            ))->toBeNull();
    });
});

/** @return list<string> */
function communicationsDigestFlagMatches(?string $modulesRoot = null): array
{
    $root = $modulesRoot ?? base_path('modules');
    if (! is_dir($root)) {
        throw new RuntimeException('modules directory is missing; an empty digest-flag scan is not a pass');
    }

    $matches = [];
    $scanned = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $path = $file->getPathname();
        if (! str_contains($path, DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR)) {
            continue;
        }

        $source = file_get_contents($path);
        if (! is_string($source)) {
            throw new RuntimeException('Unreadable module source: '.$path);
        }
        $scanned++;
        if (preg_match('/delivered_in_digest.*true/', $source) !== 1) {
            continue;
        }

        $matches[] = 'modules/'.str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1));
    }

    if ($scanned === 0) {
        throw new RuntimeException('Empty module source audit cannot pass.');
    }
    sort($matches);

    return $matches;
}

function communicationsDigestFlagViolation(string $relative, string $source): ?string
{
    if (preg_match('/delivered_in_digest.*true/', $source) !== 1) {
        return null;
    }

    if (str_ends_with($relative, 'Application/Digest/DigestJob.php') || str_contains($relative, '/Detectors/')) {
        return null;
    }

    return $relative;
}
