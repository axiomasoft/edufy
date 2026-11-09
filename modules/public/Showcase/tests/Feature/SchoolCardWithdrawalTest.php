<?php

declare(strict_types=1);

namespace Showcase\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\Test;
use Showcase\Application\PublicCard\PublicSchoolCardShowcaseService;
use Showcase\Contracts\PublicSchoolCardOwnerPort;
use Showcase\Tests\Support\SyntheticPublicSchoolCardOwnerWitness;

final class SchoolCardWithdrawalTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000002101';
    private const string PUBLIC_REF_A = '01960000-0000-7000-8000-000000002102';

    /**
     * @return array<string, mixed>
     */
    private function makeEvent(string $name, int $revision, string $eventId): array
    {
        return [
            'event_id' => $eventId,
            'name' => $name,
            'version' => 1,
            'producer' => 'school',
            'occurred_at' => '2026-11-07T12:00:00Z',
            'correlation_id' => $eventId,
            'causation_id' => $eventId,
            'scope' => [
                'type' => 'school',
                'owner' => 'school',
                'id' => self::SCHOOL_A,
                'purpose' => 'showcase.public_card',
            ],
            'aggregate_id' => self::PUBLIC_REF_A,
            'revision' => $revision,
            'payload' => ['kind' => 'school_card'],
        ];
    }

    #[Test]
    public function enforces_monotonic_tombstone_out_of_order_delivery_same_revision_conflict_quarantine_and_bounded_rebuild(): void
    {
        $witness = new SyntheticPublicSchoolCardOwnerWitness();
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');
        $this->app->instance(PublicSchoolCardOwnerPort::class, $witness);

        $service = $this->app->make(PublicSchoolCardShowcaseService::class);

        // Out-of-order: r2 withdrawal arrives BEFORE unseen r1 publish (N5, N10)
        $r2Res = $service->handleEvent(
            $this->makeEvent('schoolorg.public_card.withdrawn', 2, '01960000-0000-7000-8000-000000002110'),
            $now,
        );
        self::assertSame('tombstoned', $r2Res['status']);
        self::assertSame(2, $r2Res['revision']);

        // Delayed r1 publish arrives after r2 tombstone -> ignored, cannot resurrect r1! (N5)
        $witness->putPublishedCard(self::SCHOOL_A, self::PUBLIC_REF_A, 1, 'Stale R1', $now->addMinutes(4));
        $r1Late = $service->handleEvent(
            $this->makeEvent('schoolorg.public_card.published', 1, '01960000-0000-7000-8000-000000002111'),
            $now->addSeconds(10),
        );
        self::assertSame('superseded_by_tombstone', $r1Late['status']);
        self::assertNull($service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addSeconds(15)));

        // Identical duplicate r2 withdrawal is a no-op (N6)
        $r2Dup = $service->handleEvent(
            $this->makeEvent('schoolorg.public_card.withdrawn', 2, '01960000-0000-7000-8000-000000002112'),
            $now->addSeconds(20),
        );
        self::assertSame('duplicate_noop', $r2Dup['status']);

        // Conflicting r2 published event at same revision 2 triggers conflict quarantine! (N6)
        $r2Conflict = $service->handleEvent(
            $this->makeEvent('schoolorg.public_card.published', 2, '01960000-0000-7000-8000-000000002113'),
            $now->addSeconds(25),
        );
        self::assertSame('quarantined_conflict', $r2Conflict['status']);
        self::assertNull($service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addSeconds(30)));

        // Fresh approved r3 > 2 republishes and clears quarantine (N6)
        $witness->putPublishedCard(self::SCHOOL_A, self::PUBLIC_REF_A, 3, 'Гимназия № 3 (R3)', $now->addMinutes(4));
        $r3Pub = $service->handleEvent(
            $this->makeEvent('schoolorg.public_card.published', 3, '01960000-0000-7000-8000-000000002114'),
            $now->addSeconds(35),
        );
        self::assertSame('projected', $r3Pub['status']);
        $renderedR3 = $service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addSeconds(40));
        self::assertSame('Гимназия № 3 (R3)', $renderedR3['display_name'] ?? null);

        // Bounded rebuild with cursor expiry recovery and atomic generation switch (N11)
        $witness->snapshotEntries = [
            ['public_ref' => self::PUBLIC_REF_A, 'revision' => 3, 'state' => 'published'],
            ['public_ref' => self::PUBLIC_REF_A, 'revision' => 4, 'state' => 'published'],
        ];
        $witness->snapshotRevision = 4;
        $witness->expireCursorOnPage2 = true;
        $witness->putPublishedCard(self::SCHOOL_A, self::PUBLIC_REF_A, 4, 'Гимназия № 3 (R4 Rebuilt)', $now->addMinutes(4));

        $rebuildRes = $service->runBoundedRebuild(self::SCHOOL_A, 1, $now->addSeconds(50));
        self::assertSame('completed', $rebuildRes['status']);
        self::assertGreaterThanOrEqual(2, $rebuildRes['active_generation']);

        $renderedR4 = $service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addSeconds(55));
        self::assertSame('Гимназия № 3 (R4 Rebuilt)', $renderedR4['display_name'] ?? null);
    }
}
