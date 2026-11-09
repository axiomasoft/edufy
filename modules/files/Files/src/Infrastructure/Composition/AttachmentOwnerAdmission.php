<?php

declare(strict_types=1);

namespace Files\Infrastructure\Composition;

use Closure;
use Edufy\Runtime\Capabilities;
use Edufy\Runtime\CapabilityUnavailable;
use ReflectionClass;
use ReflectionFunction;

/** Local PHP callbacks are not a remote object authorization contract. */
final readonly class AttachmentOwnerAdmission
{
    public const string CAPABILITY = 'files.attachments.owner-contract';

    public function __construct(private Capabilities $manifest) {}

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
        if (! is_string($path) || (! str_contains($path, '/modules/files/Files/') && ! str_contains($path, '/edufy/files/'))) {
            $this->unavailable();
        }
    }

    private function unavailable(): never
    {
        $this->manifest->requireCapability(self::CAPABILITY);
        throw new CapabilityUnavailable(self::CAPABILITY, 'files', 'Foreign PHP callbacks require the B3 owner contract adapter.');
    }
}
