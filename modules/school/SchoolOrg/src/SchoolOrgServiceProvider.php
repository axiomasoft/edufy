<?php

declare(strict_types=1);

namespace SchoolOrg;

use SchoolOrg\Infrastructure\Providers\SchoolOrgServiceProviderRegistration;

/**
 * Thin composition root for SchoolOrg (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in SchoolOrgServiceProviderRegistration.
 */
final class SchoolOrgServiceProvider extends SchoolOrgServiceProviderRegistration {}
