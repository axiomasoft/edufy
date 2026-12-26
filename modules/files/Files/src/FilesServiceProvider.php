<?php

declare(strict_types=1);

namespace Files;

use Files\Infrastructure\Providers\FilesServiceProviderRegistration;

/**
 * Thin composition root for Files (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in FilesServiceProviderRegistration.
 */
final class FilesServiceProvider extends FilesServiceProviderRegistration {}
