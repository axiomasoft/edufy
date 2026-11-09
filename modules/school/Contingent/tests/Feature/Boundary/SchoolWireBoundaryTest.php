<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Tests\Support\SanctionEventsConsumerCases;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;

/**
 * Staff-membership effects of moderation sanctions. School applies them from events
 * (SanctionEventsConsumer): moderation.sanction.issued v2, appeal.resolved v2,
 * sanction.revoked and sanction.expired. The synchronous school.platform_ban_staff_membership.*
 * commands are gone; their cases are not reintroduced here.
 */
final class SchoolWireBoundaryTest extends ServiceTestCase
{
    use CommittedDatabase, SanctionEventsConsumerCases;
}
