<?php

declare(strict_types=1);

namespace Files;

use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader;

/** Inert source witness, copied only into the owned Composer probe tree. */
final class RegistryCaptureProvider
{
    public function __construct(public object $app) {}

    public function boot(mixed &$reference, mixed $capture): void
    {
        $nested = static function (): int {
            return 1;
        };
        $this->app->make(RetentionReaderRegistrar::class)->register(
            id: 'fixture.scalar', readerClass: AttachmentRetentionHoldReader::class,
            factory: static function () use (&$reference): AttachmentRetentionHoldReader {
                $GLOBALS['registry_fixture_body']++;
                return $GLOBALS['registry_fixture_reader'];
            },
        );
        $this->app->make(RetentionReaderRegistrar::class)->register(
            id: 'fixture.nested', readerClass: AttachmentRetentionHoldReader::class,
            factory: static function () use ($nested): AttachmentRetentionHoldReader {
                $GLOBALS['registry_fixture_body']++;
                return $GLOBALS['registry_fixture_reader'];
            },
        );
        $this->app->make(RetentionReaderRegistrar::class)->register(
            id: 'fixture.capture', readerClass: AttachmentRetentionHoldReader::class,
            factory: static function () use ($capture): AttachmentRetentionHoldReader {
                $GLOBALS['registry_fixture_body']++;
                return $GLOBALS['registry_fixture_reader'];
            },
        );
    }
}
