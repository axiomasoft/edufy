<?php

declare(strict_types=1);

namespace ContentStudio;

use ContentStudio\Infrastructure\Providers\ContentStudioServiceProviderRegistration;

/**
 * Thin composition root for ContentStudio (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in ContentStudioServiceProviderRegistration.
 */
final class ContentStudioServiceProvider extends ContentStudioServiceProviderRegistration {}
