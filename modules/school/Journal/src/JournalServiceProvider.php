<?php

declare(strict_types=1);

namespace Journal;

use Journal\Infrastructure\Providers\JournalServiceProviderRegistration;

/**
 * Thin composition root for Journal (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in JournalServiceProviderRegistration.
 */
final class JournalServiceProvider extends JournalServiceProviderRegistration {}
