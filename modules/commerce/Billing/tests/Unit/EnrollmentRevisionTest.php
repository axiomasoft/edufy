<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Infrastructure\Tariffler\EnrollmentRevision;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class EnrollmentRevisionTest extends TestCase
{
    public function test_carrier_close_fences_same_second_observations_including_persisted_microsecond_revisions(): void
    {
        $restored = new DateTimeImmutable('2026-11-30T12:00:00.100000Z');
        $closed = new DateTimeImmutable('2026-11-30T12:00:00.900000Z');
        $carrierRevision = EnrollmentRevision::at($closed->setMicrosecond(0), closed: true);

        self::assertSame(EnrollmentRevision::at($closed, closed: true), $carrierRevision);
        self::assertGreaterThan(EnrollmentRevision::at($restored, closed: false), $carrierRevision);
        self::assertGreaterThan((int) $restored->format('Uu'), $carrierRevision);
        self::assertGreaterThan($carrierRevision, EnrollmentRevision::at($restored->modify('+1 second'), closed: false));
    }
}
