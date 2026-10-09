<?php

declare(strict_types=1);

namespace Files\Infrastructure\Composition;

use App\Runtime\CapabilityUnavailable;
use App\Runtime\CompositionManifest;
use Closure;
use ReflectionClass;
use ReflectionFunction;

/** Local PHP callbacks are not a remote object authorization contract. */
final readonly class AttachmentOwnerAdmission
{
    public const string CAPABILITY = 'files.attachments.owner-contract';

    public function __construct(private CompositionManifest $manifest) {}

    public function assertType(string $attachableType): void
    {
        if ($attachableType !== '' && $attachableType !== 'att_files' && ! str_starts_with($attachableType, 'Files\\')) {
            $this->unavailable();
        }
    }

    public function assertCallback(object $callback): void
    {
        $reflection = $callback instanceof Closure ? new ReflectionFunction($callback) : new ReflectionClass($callback);
        $path = $reflection->getFileName();
        $base = $this->manifest->selection->receipt['base_path'].'/';
        if (! is_string($path) || ! str_starts_with($path, $base.'modules/files/Files/')) {
            $this->unavailable();
        }
        $relative = substr($path, strlen($base));
        $expected = $this->manifest->selection->receipt['artifact']['files'][$relative] ?? null;
        if (! is_string($expected) || ! hash_equals($expected, hash_file('sha256', $path))) {
            $this->unavailable();
        }
    }

    private function unavailable(): never
    {
        $this->manifest->requireCapability(self::CAPABILITY);
        throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'Foreign PHP callbacks require the B3 owner contract adapter.');
    }
}
