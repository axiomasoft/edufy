<?php

declare(strict_types=1);

namespace Showcase\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Showcase\Application\PublicCard\PublicSchoolCardShowcaseService;
use Showcase\Contracts\PublicSchoolCardOwnerPort;
use Showcase\Tests\Support\SyntheticPublicSchoolCardOwnerWitness;

final class PublicSchoolCardTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string SCHOOL_A = '01960000-0000-7000-8000-000000002001';
    private const string PUBLIC_REF_A = '01960000-0000-7000-8000-000000002002';

    /**
     * @param  array<string, mixed>  $payloadOverride
     * @return array<string, mixed>
     */
    private function makeEvent(string $name, int $revision, string $eventId, array $payloadOverride = ['kind' => 'school_card']): array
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
            'payload' => $payloadOverride,
        ];
    }

    #[Test]
    public function projects_reference_only_event_via_owner_read_and_renders_whitelisted_anonymous_card(): void
    {
        $witness = new SyntheticPublicSchoolCardOwnerWitness();
        $now = CarbonImmutable::parse('2026-11-07T12:00:00Z');
        $witness->putPublishedCard(self::SCHOOL_A, self::PUBLIC_REF_A, 1, 'Школа № 1', $now->addMinutes(4));
        $this->app->instance(PublicSchoolCardOwnerPort::class, $witness);

        $service = $this->app->make(PublicSchoolCardShowcaseService::class);

        // Whole-envelope rejection when event payload carries display_name or extra keys (N4)
        try {
            $service->handleEvent(
                $this->makeEvent('schoolorg.public_card.published', 1, '01960000-0000-7000-8000-000000002010', [
                    'kind' => 'school_card',
                    'display_name' => 'Forbidden inline text',
                ]),
                $now,
            );
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('reference_only_event_payload_whitelist_violation', $e->getMessage());
        }

        // Valid reference-only event projects r1
        $res = $service->handleEvent(
            $this->makeEvent('schoolorg.public_card.published', 1, '01960000-0000-7000-8000-000000002011'),
            $now,
        );
        self::assertSame('projected', $res['status']);
        self::assertSame(1, $res['revision']);

        // Anonymous render returns ONLY public_ref and display_name (never school_id or internal metadata - N1, N12)
        $rendered = $service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addMinute());
        self::assertSame([
            'public_ref' => self::PUBLIC_REF_A,
            'display_name' => 'Школа № 1',
        ], $rendered);

        // If owner read returns extra forbidden fields (e.g. student_id or contact_email), whole response is rejected and card is hidden (N4, N8)
        $witness->putPublishedCard(self::SCHOOL_A, self::PUBLIC_REF_A, 1, 'Школа № 1', $now->addMinutes(4), [
            'student_id' => 'secret-student-uuid',
        ]);
        self::assertNull($service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addMinutes(2)));

        // If owner times out during anonymous render, card is hidden (never falls back to cached text - O4, N8)
        $witness->putPublishedCard(self::SCHOOL_A, self::PUBLIC_REF_A, 1, 'Школа № 1', $now->addMinutes(4));
        $witness->failWithTimeout = true;
        self::assertNull($service->renderAnonymousCard(self::SCHOOL_A, self::PUBLIC_REF_A, $now->addMinutes(2)));
    }
}
