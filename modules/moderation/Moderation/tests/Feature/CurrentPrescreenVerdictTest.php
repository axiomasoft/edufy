<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Domain\Models\PrescreenVerdict;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;

/** Actual owner persistence/current observations; disabled provider and trusted human decision are explicit fixtures. */
#[Group('k1-real')]
final class CurrentPrescreenVerdictTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $school;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        $this->school = (string) Str::uuid7();
        $this->app->instance(EntitlementPort::class, new class implements EntitlementPort
        {
            public function isAgentEnabled(string $schoolId, string $agentCode): bool
            {
                self::assertOutsideTransaction();

                return false;
            }

            public function creditGrant(string $schoolId): ?string
            {
                self::assertOutsideTransaction();

                return null;
            }

            private static function assertOutsideTransaction(): void
            {
                Assert::assertSame(0, DB::transactionLevel());
            }
        });
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_owner_selects_policy_and_preserves_immutable_replay_then_revokes_current_status(): void
    {
        self::assertSame('moderation_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->scope(function (): void {
            $owner = app(PrescreenDecisions::class);
            $request = $this->input();
            self::assertArrayNotHasKey('policy_version', $request);
            $first = $owner->request('community', $request);
            self::assertSame(['held', false, true, PrescreenDecisions::POLICY_VERSION],
                [$first['verdict'], $first['complete'], $first['current'], $first['policy_version']]);
            self::assertSame($first, $owner->request('community', $request));
            self::assertSame(1, PrescreenVerdict::query()->count());
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.provider.unconfigured')->count());
            $this->rejected(fn () => $owner->request('community', [...$request, 'snapshot' => ['body' => 'changed'],
                'content_hash' => hash('sha256', 'changed')]), BoundaryRejected::CONFLICT);
            $actor = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
            $allowed = $owner->completeHeld($first['held_id'], true, $actor);
            self::assertSame(['allowed', true, true], [$allowed['verdict'], $allowed['complete'], $allowed['current']]);
            self::assertSame($allowed, $owner->request('community', $request));
            $revoked = $owner->revoke($first['prescreen_id'], $actor, $allowed['revision'], 'explicit human fixture');
            self::assertSame(['rejected', 'revoked', false], [$revoked['verdict'], $revoked['status'], $revoked['current']]);
            self::assertSame($revoked, $owner->status($first['prescreen_id']));
            self::assertSame($revoked, $owner->request('community', $request));
            self::assertSame($revoked, $owner->revoke($first['prescreen_id'], $actor, null, 'retry'));
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.verdict.revoked')->count());
        });
    }

    public function test_new_revision_and_noncurrent_policy_never_report_the_old_verdict_current(): void
    {
        $this->scope(function (): void {
            $owner = app(PrescreenDecisions::class);
            $request = $this->input();
            $first = $owner->request('community', $request);
            $next = $owner->request('community', [...$request, 'object_revision' => 2]);
            self::assertFalse($owner->status($first['prescreen_id'])['current']);
            self::assertTrue($owner->status($next['prescreen_id'])['current']);
            $this->rejected(fn () => $owner->request('community', $request), BoundaryRejected::STALE);
            // Explicit negative persisted-policy fixture, not a new policy producer.
            $copy = PrescreenVerdict::query()->findOrFail($next['prescreen_id'])->replicate();
            $copy->policy_version = PrescreenDecisions::POLICY_VERSION + 1;
            $copy->save();
            self::assertFalse($owner->status($copy->id)['current']);
            self::assertSame(PrescreenDecisions::POLICY_VERSION, $owner->status($next['prescreen_id'])['policy_version']);
        });
    }

    private function input(): array
    {
        return ['owner' => 'community', 'object_type' => 'message', 'object_id' => 'immutable-current-proposal',
            'object_revision' => 1, 'snapshot' => ['body' => 'body'], 'content_hash' => hash('sha256', 'body'),
            'school_id' => $this->school, 'age_band' => 'unknown', 'surface' => 'school_messenger', 'minor_surface' => true];
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function rejected(callable $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('Expected owner refusal.');
        } catch (BoundaryRejected $error) {
            self::assertSame($reason, $error->reason);
        }
    }
}
