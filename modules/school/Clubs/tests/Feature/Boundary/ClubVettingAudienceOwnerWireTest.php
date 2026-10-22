<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Boundary;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Clubs\Infrastructure\Unavailable\IdentityPlatformModerationReader;
use Clubs\Presentation\Internal\ClubVettingAudienceContribution;
use Clubs\Tests\Support\ClubVisibilityFixtures;
use Clubs\Tests\Support\OwnerDoubles;
use Contingent\Presentation\Internal\AudienceContributions;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once dirname(__DIR__, 2).'/Support/functions.php';
require_once dirname(__DIR__, 2).'/Support/ClubVisibilityFixtures.php';

/**
 * The club_vetting_recipients selector of school.audience.resolve: Contingent owns the operation, the Clubs provider
 * contributes the selector through the real school wire kernel with the production registry, the school_runtime LOGIN and
 * real Clubs rows. Recipients are the owner reader's answer; a verification of another tenant never reaches the reader and a
 * review authority that is not admitted stays unavailable (never an empty audience).
 */
final class ClubVettingAudienceOwnerWireTest extends ServiceTestCase
{
    use ClubVisibilityFixtures, CommittedDatabase;

    private const string BEARER = 'club-vetting-audience-bearer-00001';

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        OwnerDoubles::bind();
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->grant(['school.audience.resolve']);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    /** @param list<string> $operations */
    private function grant(array $operations): void
    {
        config()->set('school.wire.credentials', [['caller' => 'notifications', 'sha256' => hash('sha256', self::BEARER), 'testing' => true, 'operations' => $operations]]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
    }

    /** @param array<string, mixed> $payload */
    private function resolve(array $payload, ?string $scopeSchool, ?string $bearer = self::BEARER): TestResponse
    {
        $client = $bearer === null ? $this->flushHeaders() : $this->withToken($bearer);

        return $client->postJson('/internal/v1/audience/resolve', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
            'scope' => ['type' => $scopeSchool === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $scopeSchool, 'purpose' => 'audience.resolve'],
            'reason' => null, 'payload' => $payload, 'expected_revision' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function selector(?string $school, string $verification, string $status, ?string $kind): array
    {
        return ['school_id' => $school, 'selector' => ClubVettingAudienceContribution::SELECTOR, 'class_id' => null, 'student_id' => null, 'permission' => null,
            'roles' => [], 'include_historical' => false, 'club_vetting' => ['verification_id' => $verification, 'status' => $status, 'resolution_kind' => $kind]];
    }

    public function test_the_clubs_provider_contributes_the_selector_to_the_contingent_registry(): void
    {
        self::assertNotNull(app(AudienceContributions::class)->for(ClubVettingAudienceContribution::SELECTOR));
        self::assertNull(app(AudienceContributions::class)->for('no_such_selector'));
    }

    public function test_a_school_verification_names_its_applicant_for_supported_statuses(): void
    {
        $school = $this->newSchool();
        $applicant = $this->account();
        $ids = $this->verificationOf($school, $applicant, 'withdrawn');

        foreach ([['withdrawn', 'withdrawn'], ['rejected', 'rejected']] as [$status, $kind]) {
            $response = $this->resolve($this->selector($school, $ids['verification'], $status, $kind), $school);
            self::assertSame(200, $response->status(), (string) $response->getContent());
            self::assertSame(['actor_ids' => [$applicant], 'complete' => true], $response->json('data.result'));
        }
        $held = $this->resolve($this->selector($school, $ids['verification'], 'prescreen_hold', null), $school);
        self::assertSame([$applicant], $held->json('data.result.actor_ids'));
    }

    public function test_a_platform_verification_is_served_on_the_platform_scope_only(): void
    {
        $school = $this->newSchool();
        $applicant = $this->account();
        $platform = $this->verificationOf(null, $applicant, 'withdrawn');
        $inSchool = $this->verificationOf($school, $this->account(), 'withdrawn');

        $own = $this->resolve($this->selector(null, $platform['verification'], 'withdrawn', 'withdrawn'), null);
        self::assertSame(200, $own->status(), (string) $own->getContent());
        self::assertSame([$applicant], $own->json('data.result.actor_ids'));

        self::assertSame(403, $this->resolve($this->selector(null, $inSchool['verification'], 'withdrawn', 'withdrawn'), null)->status());
        self::assertSame(403, $this->resolve($this->selector($school, $platform['verification'], 'withdrawn', 'withdrawn'), $school)->status());
    }

    public function test_another_tenants_verification_is_denied_before_any_recipient_is_read(): void
    {
        [$mine, $theirs] = [$this->newSchool(), $this->newSchool()];
        $foreignApplicant = $this->account();
        $foreign = $this->verificationOf($theirs, $foreignApplicant, 'withdrawn');

        $denied = $this->resolve($this->selector($mine, $foreign['verification'], 'withdrawn', 'withdrawn'), $mine);
        self::assertSame(403, $denied->status());
        self::assertStringNotContainsString($foreignApplicant, (string) $denied->getContent());

        $mismatch = $this->resolve($this->selector($theirs, $foreign['verification'], 'withdrawn', 'withdrawn'), $mine);
        self::assertSame(403, $mismatch->status());
        self::assertStringNotContainsString($foreignApplicant, (string) $mismatch->getContent());
        self::assertSame(403, $this->resolve($this->selector($theirs, $foreign['verification'], 'withdrawn', 'withdrawn'), null)->status());
        self::assertSame(403, $this->resolve($this->selector($mine, (string) Str::uuid7(), 'withdrawn', 'withdrawn'), $mine)->status());
    }

    public function test_a_school_verification_under_review_names_its_applicant_and_the_school_reviewers(): void
    {
        $school = $this->newSchool();
        $applicant = $this->account();
        $reviewer = $this->account();
        $this->makeReviewer($school, $reviewer);
        $ids = $this->verificationOf($school, $applicant, 'in_review');

        foreach ([['submitted', null], ['in_review', null], ['approved', 'approved'], ['rejected', 'revoked']] as [$status, $kind]) {
            $response = $this->resolve($this->selector($school, $ids['verification'], $status, $kind), $school);
            self::assertSame(200, $response->status(), (string) $response->getContent());
            self::assertEqualsCanonicalizing([$applicant, $reviewer], $response->json('data.result.actor_ids'), $status);
            self::assertTrue($response->json('data.result.complete'));
        }
        // A status that does not involve reviewers names the applicant only.
        self::assertSame([$applicant], $this->resolve($this->selector($school, $ids['verification'], 'changes_requested', null), $school)->json('data.result.actor_ids'));
    }

    public function test_an_unavailable_platform_reviewer_source_fails_closed_and_names_nobody(): void
    {
        $applicant = $this->account();
        $platform = $this->verificationOf(null, $applicant, 'in_review');
        // The platform moderator branch stays on the unavailable identity adapter: this test enables nothing.
        self::assertInstanceOf(IdentityPlatformModerationReader::class, app(PlatformModerationReader::class));

        foreach ([['submitted', null], ['in_review', null], ['rejected', 'revoked']] as [$status, $kind]) {
            $response = $this->resolve($this->selector(null, $platform['verification'], $status, $kind), null);
            self::assertSame(503, $response->status(), (string) $response->getContent());
            self::assertStringNotContainsString($applicant, (string) $response->getContent());
            self::assertNull($response->json('data.result'));
        }
        // No reviewer source is consulted for a platform approval: the applicant alone, never a fabricated empty answer.
        self::assertSame([$applicant], $this->resolve($this->selector(null, $platform['verification'], 'approved', 'approved'), null)->json('data.result.actor_ids'));
    }

    public function test_an_invalid_payload_is_rejected(): void
    {
        $school = $this->newSchool();
        $ids = $this->verificationOf($school, $this->account(), 'withdrawn');
        $valid = $this->selector($school, $ids['verification'], 'withdrawn', 'withdrawn');

        self::assertSame(422, $this->resolve([...$valid, 'club_vetting' => null], $school)->status());
        self::assertSame(422, $this->resolve([...$valid, 'club_vetting' => ['verification_id' => 'x', 'status' => 'withdrawn', 'resolution_kind' => 'withdrawn']], $school)->status());
        self::assertSame(422, $this->resolve([...$valid, 'club_vetting' => ['verification_id' => $ids['verification'], 'status' => '', 'resolution_kind' => null]], $school)->status());
        self::assertSame(422, $this->resolve([...$valid, 'club_vetting' => ['verification_id' => $ids['verification'], 'status' => 'withdrawn', 'resolution_kind' => 'approved']], $school)->status());
        self::assertSame(422, $this->resolve([...$valid, 'club_vetting' => ['verification_id' => $ids['verification'], 'status' => 'nonsense', 'resolution_kind' => null]], $school)->status());
        self::assertSame(422, $this->resolve([...$valid, 'extra' => 1], $school)->status());
    }

    public function test_a_missing_or_unknown_bearer_is_refused(): void
    {
        $school = $this->newSchool();
        $ids = $this->verificationOf($school, $this->account(), 'withdrawn');
        $payload = $this->selector($school, $ids['verification'], 'withdrawn', 'withdrawn');

        self::assertSame(401, $this->resolve($payload, $school, null)->status());
        self::assertSame(401, $this->resolve($payload, $school, 'an-unknown-bearer-secret-that-is-not-signed')->status());
    }

    public function test_a_signed_bearer_without_the_operation_grant_is_refused(): void
    {
        $school = $this->newSchool();
        $ids = $this->verificationOf($school, $this->account(), 'withdrawn');
        $this->grant(['school.visibility.check']);

        self::assertSame(403, $this->resolve($this->selector($school, $ids['verification'], 'withdrawn', 'withdrawn'), $school)->status());
    }
}
