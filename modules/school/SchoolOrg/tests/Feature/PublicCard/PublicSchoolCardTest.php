<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\PublicCard;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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

final class PublicSchoolCardTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string ADMIN_A = '01960000-0000-7000-8000-000000001001';
    private const string DIRECTOR_B = '01960000-0000-7000-8000-000000001002';

    #[Test]
    public function publishes_approved_card_with_reference_only_event_and_ignores_private_school_rename_until_reapproved(): void
    {
        $type = SchoolType::factory()->create();
        $network = SchoolNetwork::factory()->create();
        $school = School::factory()->create(['type_id' => $type->id, 'network_id' => $network->id, 'name' => 'Private Internal Name', 'is_active' => true]);
        $schoolId = (string) $school->id;

        $witness = new SyntheticPublicCardAuthorityWitness();
        $witness->grantSchoolAdmin(self::ADMIN_A, $schoolId, ['publish', 'withdraw'], 'school-admin');
        $witness->grantSchoolAdmin(self::DIRECTOR_B, $schoolId, ['publish', 'withdraw'], 'director');
        $this->app->instance(PublicCardAuthorityPort::class, $witness);

        $service = $this->app->make(PublicSchoolCardService::class);
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');

        // Director, teacher, or AI actor is forbidden from publishing public card (N3)
        try {
            $service->publishApprovedCard('op-dir', self::DIRECTOR_B, $schoolId, 'Gymnasium 1', true, $now);
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('forbidden', $e->getMessage());
        }

        // HTML markup in display_name is rejected
        try {
            $service->publishApprovedCard('op-html', self::ADMIN_A, $schoolId, '<script>alert(1)</script>', true, $now);
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('display_name_contains_html_markup', $e->getMessage());
        }

        // Publish r1 by school-admin with human no-PII confirmation
        $published = $service->publishApprovedCard('op-pub-1', self::ADMIN_A, $schoolId, 'Гимназия № 42', true, $now);
        $card = $published['card'];
        $event = $published['event'];

        self::assertSame(1, $card->current_revision);
        self::assertSame('published', $card->state);
        self::assertSame('schoolorg.public_card.published', $event['name']);
        self::assertSame(['kind' => 'school_card'], $event['payload']);
        self::assertArrayNotHasKey('display_name', $event['payload']);

        // Private org_schools.name edit does NOT change public card display_name or revision (N13)
        $this->app->make(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
            School::query()->whereKey($schoolId)->update(['name' => 'Secret Unapproved Rename']);
        });

        $readReply = $service->read(
            callerService: 'public',
            operationId: 'op-read-1',
            scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'showcase.public_card'],
            expectedRevision: 1,
            payload: ['public_ref' => $card->public_ref],
            now: $now->addSeconds(10),
        );
        self::assertSame('Гимназия № 42', $readReply['data']['fields']['display_name']);

        // Loss of original initiator's admin role does NOT auto-withdraw the institutional card (N3, N13)
        $witness->revokeActor(self::ADMIN_A);
        $stillPublished = $service->read(
            callerService: 'public',
            operationId: 'op-read-2',
            scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'showcase.public_card'],
            expectedRevision: 1,
            payload: ['public_ref' => $card->public_ref],
            now: $now->addSeconds(20),
        );
        self::assertSame('published', $stillPublished['data']['state']);
    }
}
