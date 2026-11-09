<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\PublicCard;

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use SchoolOrg\Application\PublicCard\PublicSchoolCardService;
use SchoolOrg\Contracts\PublicCardAuthorityPort;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\SyntheticPublicCardAuthorityWitness;

final class SchoolCardWithdrawalTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string ADMIN_A = '01960000-0000-7000-8000-000000001101';

    #[Test]
    public function explicit_withdrawal_and_school_deactivation_stop_owner_read_immediately_and_preserve_public_ref_on_republish(): void
    {
        $type = SchoolType::factory()->create();
        $network = SchoolNetwork::factory()->create();
        $school = School::factory()->create(['type_id' => $type->id, 'network_id' => $network->id, 'is_active' => true]);
        $schoolId = (string) $school->id;

        $witness = new SyntheticPublicCardAuthorityWitness();
        $witness->grantSchoolAdmin(self::ADMIN_A, $schoolId, ['publish', 'withdraw'], 'school-admin');
        $this->app->instance(PublicCardAuthorityPort::class, $witness);

        $service = $this->app->make(PublicSchoolCardService::class);
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');

        $r1 = $service->publishApprovedCard('op-w-1', self::ADMIN_A, $schoolId, 'Лицей № 10', true, $now);
        $publicRef = $r1['card']->public_ref;

        // Explicit withdrawal increments revision to 2 and strips fields on owner read
        $withdrawn = $service->withdrawCard('op-w-2', self::ADMIN_A, $schoolId, 'Admin withdrawal', $now->addMinute());
        self::assertSame(2, $withdrawn['card']->current_revision);
        self::assertSame('withdrawn', $withdrawn['card']->state);
        self::assertSame('schoolorg.public_card.withdrawn', $withdrawn['event']['name']);

        $readAfterWithdraw = $service->read(
            callerService: 'public',
            operationId: 'op-read-w',
            scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'showcase.public_card'],
            expectedRevision: 1,
            payload: ['public_ref' => $publicRef],
            now: $now->addMinutes(2),
        );
        self::assertSame(2, $readAfterWithdraw['revision']);
        self::assertSame('withdrawn', $readAfterWithdraw['data']['state']);
        self::assertArrayNotHasKey('fields', $readAfterWithdraw['data']);

        // Republishing the same school reuses the same public_ref at revision 3
        $r3 = $service->publishApprovedCard('op-w-3', self::ADMIN_A, $schoolId, 'Лицей № 10 (обновлено)', true, $now->addMinutes(3));
        self::assertSame($publicRef, $r3['card']->public_ref);
        self::assertSame(3, $r3['card']->current_revision);

        // Stale revision read (expected_revision=1 < current_revision=3) is rejected with stale_revision
        try {
            $service->read(
                callerService: 'public',
                operationId: 'op-read-stale',
                scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'showcase.public_card'],
                expectedRevision: 1,
                payload: ['public_ref' => $publicRef],
                now: $now->addMinutes(4),
            );
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('stale_revision', $e->getMessage());
        }

        // Autonomous withdrawal when school is deactivated (is_active = false)
        $deactivated = $service->deactivateSchoolAndWithdrawCard('op-deact', $schoolId, $now->addMinutes(5));
        self::assertSame(4, $deactivated['card']?->current_revision);
        self::assertSame('withdrawn', $deactivated['card']?->state);
    }
}
