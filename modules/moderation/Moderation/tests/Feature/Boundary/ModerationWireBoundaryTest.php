<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Moderation\Application\Ports\Identity\ActorPrincipals;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Domain\Models\Report;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * producer boundary (contracts/moderation/http/v1) over the real HTTP kernel of the moderation service with
 * PostgreSQL, scripted Identity/School owner doubles and the accepting K1 stub. This is a component result: product
 * owners are represented by the wire caller only; their integration runs in their own iterations.
 */
final class ModerationWireBoundaryTest extends TestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private const BEARER = 'community-moderation-bearer-secret-0001';

    private ScriptedActors $actors;

    private string $schoolA;

    private string $schoolB;

    private string $moderator;

    private string $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptOwners();
        $this->schoolA = $this->uuid();
        $this->schoolB = $this->uuid();
        $this->moderator = $this->uuid();
        $this->member = $this->uuid();
        $this->school->addStaff($this->schoolA, $this->member)->addReviewer($this->schoolA, $this->moderator);
        $this->policy('school', $this->schoolA);
        $this->policy('school', $this->schoolB);
        $this->policy('platform', null);
        $this->actors = new ScriptedActors(['moderator-token' => $this->moderator, 'member-token' => $this->member]);
        $this->app->instance(ActorPrincipals::class, $this->actors);
        config()->set('moderation.wire.credentials', [[
            'caller' => 'community',
            'sha256' => hash('sha256', self::BEARER),
            'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status', 'moderation.verdicts.revoke',
                'moderation.held_message_reports.open', 'moderation.reports.submit', 'moderation.held_prescreen_queue.enqueue',
                'moderation.listing_report_status.has_open_report', 'moderation.school_moderation_analytics_reader.open_report_count'],
            'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
        $this->app->forgetInstance(CredentialStore::class);
    }

    public function test_required_prescreen_returns_an_incomplete_held_verdict_and_replays_by_object_revision(): void
    {
        $first = $this->prescreen('Hello class', revision: 3);
        self::assertSame(200, $first->status(), (string) $first->getContent());
        $view = $first->json('data.result');
        self::assertSame(['held', 'active', false, true, 3, 1, 1], [$view['verdict'], $view['status'], $view['complete'], $view['current'],
            $view['object_revision'], $view['policy_version'], $view['revision']]);
        self::assertIsString($view['held_id']);

        // Same object revision/hash under a new operation id: the stored verdict, no second held row.
        $again = $this->prescreen('Hello class', revision: 3);
        self::assertSame($view['prescreen_id'], $again->json('data.result.prescreen_id'));
        self::assertSame(1, $this->inSchool($this->schoolA, fn (): int => PrescreenVerdict::query()->count()));

        // Same revision, other content: conflict. Older revision after a newer one: stale.
        self::assertError($this->prescreen('Changed body', revision: 3), 409, 'conflict');
        self::assertSame(200, $this->prescreen('Revision four', revision: 4)->status());
        self::assertError($this->prescreen('Late revision two', revision: 2), 409, 'stale_revision');
        $status = $this->wire('prescreen/status', ['prescreen_id' => $view['prescreen_id']]);
        self::assertFalse($status->json('data.result.current'));
    }

    public function test_status_returns_only_non_content_verdict_metadata_while_the_owner_request_and_replay_keep_the_rewritten_result(): void
    {
        $gate = \Mockery::mock(PrescreenGate::class);
        $gate->shouldReceive('screen')->once()->andReturn(['state' => 'published', 'published_body' => 'Rewritten community text']);
        $this->app->instance(PrescreenGate::class, $gate);
        $operations = ['moderation.prescreen.request', 'moderation.prescreen.status'];
        config()->set('moderation.wire.credentials', [
            ['caller' => 'community', 'sha256' => hash('sha256', self::BEARER), 'operations' => $operations, 'testing' => true],
            ['caller' => 'content', 'sha256' => hash('sha256', self::BEARER.'content'), 'operations' => $operations, 'testing' => true],
        ]);
        $this->app->forgetInstance(WireKernel::class);
        $this->app->forgetInstance(CredentialStore::class);

        $operationId = $this->uuid();
        $first = $this->prescreen('Original community text', operationId: $operationId);
        self::assertSame(200, $first->status(), (string) $first->getContent());
        self::assertSame(['allowed', 'Rewritten community text'], [$first->json('data.result.verdict'), $first->json('data.result.content_out')]);
        $replay = $this->prescreen('Original community text', operationId: $operationId);
        self::assertSame($this->canonical($first->json()), $this->canonical($replay->json()));
        self::assertSame('Rewritten community text', $replay->json('data.result.content_out'));
        $id = $first->json('data.result.prescreen_id');

        $keys = ['prescreen_id', 'verdict', 'status', 'complete', 'current', 'object_revision', 'policy_version', 'revision', 'held_id', 'reasons'];
        foreach ([self::BEARER, self::BEARER.'content'] as $bearer) {
            $status = $this->wire('prescreen/status', ['prescreen_id' => $id], bearer: $bearer);
            self::assertSame(200, $status->status(), (string) $status->getContent());
            $result = $status->json('data.result');
            self::assertSame($keys, array_keys($result));
            self::assertSame(['allowed', true, true], [$result['verdict'], $result['complete'], $result['current']]);
            self::assertStringNotContainsString('Rewritten community text', (string) $status->getContent());
        }
        // Status never rewrites the stored outcome: the original owner still replays the exact result.
        self::assertSame($this->canonical($first->json()), $this->canonical($this->prescreen('Original community text', operationId: $operationId)->json()));
    }

    public function test_policy_mismatch_bad_hash_foreign_owner_and_foreign_school_are_rejected_without_effect(): void
    {
        self::assertError($this->prescreen('Body', policyVersion: 2), 409, 'stale_revision');
        self::assertError($this->prescreen('Body', hash: hash('sha256', 'other')), 422, 'invalid');
        self::assertError($this->prescreen('Body', owner: 'marketplace'), 403, 'forbidden');
        self::assertError($this->prescreen('Body', payloadSchool: $this->schoolB), 403, 'forbidden');
        $invalid = $this->wire('prescreen/request', ['owner' => 'community']);
        self::assertSame(422, $invalid->status());
        self::assertSame(0, $this->inSchool($this->schoolA, fn (): int => PrescreenVerdict::query()->count()));
        self::assertSame(0, $this->inSchool($this->schoolB, fn (): int => PrescreenVerdict::query()->count()));
    }

    public function test_cached_prescreen_command_cannot_replay_allow_after_revoke_or_newer_revision(): void
    {
        $gate = \Mockery::mock(PrescreenGate::class);
        $gate->shouldReceive('screen')->twice()->andReturn(['state' => 'published']);
        $this->app->instance(PrescreenGate::class, $gate);
        $operationId = $this->uuid();
        $first = $this->prescreen('Body', operationId: $operationId);
        self::assertSame('allowed', $first->json('data.result.verdict'));
        self::assertSame($this->canonical($first->json()), $this->canonical($this->prescreen('Body', operationId: $operationId)->json()));
        $revoke = $this->wire('verdicts/revoke', ['prescreen_id' => $first->json('data.result.prescreen_id'), 'reason' => 'withdraw'],
            actor: 'moderator-token', expectedRevision: 1);
        self::assertSame(200, $revoke->status(), (string) $revoke->getContent());
        self::assertError($this->prescreen('Body', operationId: $operationId), 403, 'forbidden');
        self::assertSame('rejected', $this->prescreen('Body')->json('data.result.verdict'));
        self::assertSame('allowed', $this->prescreen('new body', revision: 2)->json('data.result.verdict'));
        self::assertError($this->prescreen('Body', operationId: $operationId), 409, 'stale_revision');
        self::assertError($this->prescreen('Body'), 409, 'stale_revision');
    }

    public function test_revoke_requires_a_moderator_current_revision_and_publishes_one_event(): void
    {
        $id = $this->allowedVerdict();
        $revoke = fn (?string $actor, ?int $expected = 2): TestResponse => $this->wire('verdicts/revoke',
            ['prescreen_id' => $id, 'reason' => 'policy breach'], actor: $actor, expectedRevision: $expected);

        self::assertError($revoke(null), 401, 'unauthenticated');
        self::assertError($revoke('forged-token'), 401, 'unauthenticated');
        self::assertError($revoke('member-token'), 403, 'forbidden');
        $this->actors->down = true;
        self::assertError($revoke('moderator-token'), 503, 'unavailable');
        $this->actors->down = false;
        self::assertError($revoke('moderator-token', 1), 409, 'stale_revision');
        self::assertSame([], $this->outbox('moderation.verdict.revoked'));

        $done = $revoke('moderator-token');
        self::assertSame(200, $done->status(), (string) $done->getContent());
        self::assertSame(['rejected', 'revoked', false, 3], [$done->json('data.result.verdict'), $done->json('data.result.status'),
            $done->json('data.result.current'), $done->json('data.result.revision')]);
        self::assertSame(200, $revoke('moderator-token', 3)->status());
        self::assertEquals([['verdict_id' => $id, 'owner' => 'community', 'object_revision' => 1, 'school_id' => $this->schoolA]],
            $this->outbox('moderation.verdict.revoked'));
    }

    public function test_revoke_rolls_back_the_local_effect_when_the_outbox_write_fails(): void
    {
        $id = $this->allowedVerdict();
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT prescreen_outbox_failure CHECK (name <> 'moderation.verdict.revoked')");
        try {
            $failed = $this->wire('verdicts/revoke', ['prescreen_id' => $id, 'reason' => 'policy breach'], actor: 'moderator-token', expectedRevision: 2);
            self::assertSame(503, $failed->status());
        } finally {
            DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT prescreen_outbox_failure');
        }
        $verdict = $this->inSchool($this->schoolA, fn (): PrescreenVerdict => PrescreenVerdict::query()->findOrFail($id));
        self::assertSame(['allowed', 'active', 2], [$verdict->verdict, $verdict->status, $verdict->revision]);
        self::assertSame([], $this->outbox('moderation.verdict.revoked'));
    }

    public function test_terminal_replay_rechecks_current_reviewer_session_and_actor_without_a_second_event(): void
    {
        $id = $this->allowedVerdict();
        $operationId = $this->uuid();
        $post = fn (string $actor): TestResponse => $this->wire('verdicts/revoke',
            ['prescreen_id' => $id, 'reason' => 'policy breach'], actor: $actor, expectedRevision: 2, operationId: $operationId);
        $done = $post('moderator-token');
        self::assertSame(200, $done->status(), (string) $done->getContent());

        $this->school->addReviewer($this->schoolA, $this->member);
        self::assertError($post('member-token'), 403, 'forbidden');
        $this->school->reviewers[$this->schoolA] = [];
        self::assertError($post('moderator-token'), 403, 'forbidden');
        $this->school->addReviewer($this->schoolA, $this->moderator);
        $this->actors->down = true;
        self::assertError($post('moderator-token'), 503, 'unavailable');
        $this->actors->down = false;
        self::assertError($post('revoked-token'), 401, 'unauthenticated');

        $replay = $post('moderator-token');
        self::assertSame(200, $replay->status(), (string) $replay->getContent());
        self::assertSame('true', $replay->headers->get('Edufy-Idempotent-Replay'));
        self::assertSame($this->canonical($done->json()), $this->canonical($replay->json()));
        self::assertCount(1, $this->outbox('moderation.verdict.revoked'));
    }

    public function test_report_and_held_message_cascades_are_named_and_idempotent(): void
    {
        $listing = $this->uuid();
        $submit = fn (string $hash): TestResponse => $this->wire('reports/submit', ['subject_type' => 'mkt_listings', 'subject_id' => $listing,
            'content_hash' => $hash, 'reason_code' => 'spam'], actor: 'member-token');
        $first = $submit(str_repeat('a', 64));
        self::assertSame(200, $first->status(), (string) $first->getContent());
        self::assertSame($first->json('data.result.report_id'), $submit(str_repeat('a', 64))->json('data.result.report_id'));
        self::assertNotSame($first->json('data.result.report_id'), $submit(str_repeat('b', 64))->json('data.result.report_id'));
        self::assertError($this->wire('reports/submit', ['subject_type' => 'unknown_type', 'subject_id' => $listing,
            'content_hash' => str_repeat('a', 64), 'reason_code' => 'spam'], actor: 'member-token'), 422, 'invalid');
        self::assertTrue($this->wire('listing-report-status/has-open-report', ['listing_id' => $listing])->json('data.result'));

        $key = $this->uuid();
        $open = fn (string $key, ?string $school = null): TestResponse => $this->wire('held-message-reports/open',
            ['school_id' => $school ?? $this->schoolA, 'sender_id' => $this->member, 'held_message_key' => $key]);
        $held = $open($key)->json('data.result');
        self::assertSame($held, $open($key)->json('data.result'));
        self::assertNotSame($held, $open($this->uuid())->json('data.result'));
        self::assertError($open($this->uuid(), $this->schoolB), 403, 'forbidden');
        self::assertSame(4, $this->inSchool($this->schoolA, fn (): int => Report::query()->count()));
        self::assertSame(4, $this->wire('school-moderation-analytics-reader/open-report-count', ['school_id' => $this->schoolA])->json('data.result'));
        self::assertSame(0, $this->inSchool($this->schoolB, fn (): int => Report::query()->count()));
    }

    public function test_actor_principal_timeout_is_unavailable_not_an_anonymous_report(): void
    {
        $this->actors->down = true;
        self::assertError($this->wire('reports/submit', ['subject_type' => 'mkt_listings', 'subject_id' => $this->uuid(),
            'content_hash' => str_repeat('a', 64), 'reason_code' => 'spam'], actor: 'member-token'), 503, 'unavailable');
        self::assertSame(0, $this->inSchool($this->schoolA, fn (): int => Report::query()->count()));
    }

    private function allowedVerdict(): string
    {
        $view = $this->prescreen('Allowed after review')->json('data.result');
        $this->inSchool($this->schoolA, fn () => app(ResolveHeldContent::class)->execute(heldId: $view['held_id'],
            resolution: ['verdict' => 'allow', 'original_body' => 'Allowed after review'], actorId: $this->moderator));
        $status = $this->wire('prescreen/status', ['prescreen_id' => $view['prescreen_id']])->json('data.result');
        self::assertSame(['allowed', true, 2], [$status['verdict'], $status['complete'], $status['revision']]);

        return $view['prescreen_id'];
    }

    private function prescreen(string $body, int $revision = 1, ?int $policyVersion = null, ?string $hash = null,
        string $owner = 'community', ?string $payloadSchool = null, ?string $operationId = null): TestResponse
    {
        return $this->wire('prescreen/request', array_filter([
            'owner' => $owner,
            'object_type' => 'post',
            'object_id' => 'post-0001',
            'object_revision' => $revision,
            'content_hash' => $hash ?? hash('sha256', $body),
            'snapshot' => ['body' => $body],
            'age_band' => 'teen',
            'surface' => 'school_community',
            'minor_surface' => true,
            'school_id' => $payloadSchool ?? $this->schoolA,
            'policy_version' => $policyVersion,
        ], static fn (mixed $value): bool => $value !== null), operationId: $operationId);
    }

    /** @param array<string, mixed> $payload */
    private function wire(string $path, array $payload, ?string $actor = null, ?int $expectedRevision = null, ?string $operationId = null, string $bearer = self::BEARER): TestResponse
    {
        $operation = str_replace(['-', '/'], ['_', '.'], $path);

        return $this->withToken($bearer)->postJson('/internal/v1/'.$path, [
            'operation_id' => $operationId ?? $this->uuid(),
            'correlation_id' => $this->uuid(),
            'causation_id' => null,
            'actor_credential' => $actor,
            'scope' => ['type' => 'school', 'owner' => 'moderation', 'id' => $this->schoolA, 'purpose' => $operation],
            'reason' => null,
            'payload' => $payload,
            'expected_revision' => $expectedRevision,
        ]);
    }

    private static function assertError(TestResponse $response, int $status, string $code): void
    {
        self::assertSame($status, $response->status(), (string) $response->getContent());
        self::assertSame($code, $response->json('code'));
    }

    /** PostgreSQL jsonb sorts object members; JSON values, types and list order remain exact. */
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->canonical(...), $value);
    }
}

final class ScriptedActors implements ActorPrincipals
{
    public bool $down = false;

    /** @param array<string, string> $tokens */
    public function __construct(private array $tokens) {}

    public function accountId(string $credential): ?string
    {
        if ($this->down) {
            throw new CapabilityUnavailable('moderation.identity.principals.validate', 'identity', 'wire:timeout:unknown');
        }

        return $this->tokens[$credential] ?? null;
    }
}
