<?php

declare(strict_types=1);

use AiCore\Contracts\InteractiveBiometricBoundary;
use AiCore\Infrastructure\Interactive\InteractiveBiometricBoundaryManifest;
use EdufyTools\StaticArch\File;

it('names the legal consequence of crossing the biometric boundary', function (): void {
    loadBiometricBoundary();
    $comment = (new ReflectionClass(InteractiveBiometricBoundary::class))->getDocComment();

    expect(is_string($comment))->toBe(true)
        ->and($comment)->toContain('572-ФЗ')
        ->and($comment)->toContain('300–700')
        ->and($comment)->toContain('15–20')
        ->and($comment)->toContain('1–2');
});

it('keeps session derivatives out of outbound provider payloads', function (): void {
    loadBiometricBoundary();
    $keys = InteractiveBiometricBoundaryManifest::forbiddenPayloadKeys();
    expect(in_array('transcript', $keys, true) && in_array('image_hash', $keys, true))->toBe(true);

    $violations = [];
    $files = outboundBiometricFiles();
    expect(count($files) > 0)->toBe(true);
    foreach ($files as $path) {
        $source = File::get($path);
        foreach ($keys as $key) {
            if (preg_match('/[\'"]'.preg_quote($key, '/').'[\'"]\s*=>/', $source) === 1) {
                $violations[] = str_replace(base_path().'/', '', $path).':'.$key;
            }
        }
    }

    expect($violations)->toBe([]);
});

/** @return list<string> */
function outboundBiometricFiles(): array
{
    $files = [];
    foreach (InteractiveBiometricBoundaryManifest::outboundPayloadPaths() as $relative) {
        $absolute = base_path($relative);
        if (is_dir($absolute)) {
            $before = count($files);
            foreach (File::allFiles($absolute) as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
            if (count($files) === $before) {
                throw new RuntimeException($absolute.' has no PHP payload sources');
            }

            continue;
        }

        if (! is_file($absolute)) {
            throw new RuntimeException($absolute.' does not exist');
        }
        $files[] = $absolute;
    }

    return $files;
}

/** Load only the pure contract metadata needed by this workspace source audit. */
function loadBiometricBoundary(): void
{
    foreach (['modules/ai/AiCore/src/Contracts/InteractiveBiometricBoundary.php', 'modules/ai/AiCore/src/Infrastructure/Interactive/InteractiveBiometricBoundaryManifest.php'] as $relative) {
        $path = base_path($relative);
        if (! is_file($path)) {
            throw new RuntimeException($path.' does not exist');
        }
        require_once $path;
    }
}
