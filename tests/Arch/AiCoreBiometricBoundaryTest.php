<?php

declare(strict_types=1);

use AiCore\Contracts\InteractiveBiometricBoundary;
use AiCore\Infrastructure\Interactive\InteractiveBiometricBoundaryManifest;
use Illuminate\Support\Facades\File;

it('names the legal consequence of crossing the biometric boundary', function (): void {
    $comment = (new ReflectionClass(InteractiveBiometricBoundary::class))->getDocComment();

    expect($comment)->toBeString()
        ->and($comment)->toContain('572-ФЗ')
        ->and($comment)->toContain('300–700')
        ->and($comment)->toContain('15–20')
        ->and($comment)->toContain('1–2');
});

it('keeps session derivatives out of outbound provider payloads', function (): void {
    $keys = InteractiveBiometricBoundaryManifest::forbiddenPayloadKeys();
    expect($keys)->toContain('transcript', 'image_hash');

    $violations = [];
    foreach (outboundBiometricFiles() as $path) {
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
            foreach (File::allFiles($absolute) as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }

            continue;
        }

        if (is_file($absolute)) {
            $files[] = $absolute;
        }
    }

    return $files;
}
