<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Testing\CommittedDatabase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/** Additive P4.8 owner queries through real HTTP, schemas, credentials and PostgreSQL tenant guards. */
final class ModerationReadWireTest extends TestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private const BEARER = 'school-moderation-query-bearer-secret-0001';

    private string $schoolA;

    private string $schoolB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptOwners();
        $this->schoolA = $this->uuid();
        $this->schoolB = $this->uuid();
        config()->set('moderation.wire.credentials', [
            ['caller' => 'school', 'sha256' => hash('sha256', self::BEARER),
                'operations' => ['moderation.case_status.read', 'moderation.sanctions.check'], 'testing' => true],
            ['caller' => 'school', 'sha256' => hash('sha256', self::BEARER.'denied'),
                'operations' => ['moderation.prescreen.status'], 'testing' => true],
        ]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_report_status_preserves_the_cross_school_hold_boolean_and_missing_report_is_inactive(): void
    {
        $report = $this->inSchool($this->schoolB, fn () => Report::factory()->create(['school_id' => $this->schoolB, 'status' => 'in_review']));
        $response = $this->caseStatus('report', $report->id);
        $response->assertOk();
        self::assertSame(['active' => true, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => null], $response->json('data.result'));
        $resolved = $this->inSchool($this->schoolB, fn () => Report::factory()->create(['school_id' => $this->schoolB, 'status' => 'resolved', 'resolution' => 'none']));
        self::assertFalse($this->caseStatus('report', $resolved->id)->assertOk()->json('data.result.active'));
        self::assertFalse($this->caseStatus('report', $this->uuid())->assertOk()->json('data.result.active'));
    }

    public function test_listing_status_preserves_open_confirmed_and_tenant_semantics(): void
    {
        foreach ([['open', null, true, false], ['in_review', null, true, true],
            ['resolved', 'none', false, false], ['resolved', 'content_hidden', false, true]] as [$status, $resolution, $open, $confirmed]) {
            $listing = $this->uuid();
            $this->inSchool($this->schoolA, fn () => Report::factory()->create([
                'school_id' => $this->schoolA, 'reportable_type' => 'mkt_listings', 'reportable_id' => $listing,
                'status' => $status, 'resolution' => $resolution,
            ]));
            $this->inSchool($this->schoolB, fn () => Report::factory()->create([
                'school_id' => $this->schoolB, 'reportable_type' => 'mkt_listings', 'reportable_id' => $listing, 'status' => 'in_review',
            ]));
            self::assertSame(['active' => null, 'has_open_report' => $open, 'has_confirmed_violation' => $confirmed, 'open_report_count' => null],
                $this->caseStatus('listing', $listing)->assertOk()->json('data.result'));
        }
    }

    public function test_school_count_is_a_read_and_rejects_foreign_school_and_platform_scope(): void
    {
        $this->inSchool($this->schoolA, fn () => Report::factory()->create(['school_id' => $this->schoolA]));
        $this->inSchool($this->schoolA, fn () => Report::factory()->create(['school_id' => $this->schoolA, 'status' => 'resolved']));
        $this->inSchool($this->schoolB, fn () => Report::factory()->create(['school_id' => $this->schoolB]));
        self::assertSame(['active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => 1],
            $this->caseStatus('school', $this->schoolA)->assertOk()->json('data.result'));
        $this->caseStatus('school', $this->schoolB)->assertForbidden();
        $this->wire('case-status/read', ['subject_type' => 'school', 'subject_id' => $this->schoolA], platform: true)->assertForbidden();
        self::assertSame(0, DB::table('mod_wire_commands')->count());
        self::assertSame(0, DB::table('carrier_outbox')->count());
    }

    public function test_teaching_returns_all_active_blocking_ids_across_schools_without_reinterpreting_dates(): void
    {
        $actor = $this->uuid();
        $schoolSanction = $this->inSchool($this->schoolB, fn () => Sanction::factory()->create([
            'school_id' => $this->schoolB, 'user_id' => $actor, 'kind' => 'teaching_suspension', 'ends_at' => now()->subDay(),
        ]));
        $platformSanction = $this->inPlatform(fn () => Sanction::factory()->create([
            'school_id' => null, 'user_id' => $actor, 'kind' => 'platform_ban', 'starts_at' => now()->addDay(),
        ]));
        $this->inSchool($this->schoolA, function () use ($actor): void {
            Sanction::factory()->create(['school_id' => $this->schoolA, 'user_id' => $actor, 'kind' => 'warning']);
            Sanction::factory()->create(['school_id' => $this->schoolA, 'user_id' => $actor, 'kind' => 'teaching_suspension', 'status' => 'revoked']);
            Sanction::factory()->create(['school_id' => $this->schoolA, 'kind' => 'teaching_suspension']);
        });
        $ids = [$schoolSanction->id, $platformSanction->id];
        sort($ids);
        foreach ([false, true] as $platform) {
            self::assertSame(['blocked' => true, 'sanction_ids' => $ids],
                $this->wire('sanctions/check', ['actor_id' => $actor, 'capability' => 'teaching'], platform: $platform)->assertOk()->json('data.result'));
        }
        $singleActor = $this->uuid();
        $single = $this->inSchool($this->schoolB, fn () => Sanction::factory()->create([
            'school_id' => $this->schoolB, 'user_id' => $singleActor, 'kind' => 'teaching_suspension',
        ]));
        $this->inPlatform(fn () => Sanction::factory()->create([
            'school_id' => null, 'user_id' => $singleActor, 'kind' => 'platform_ban', 'status' => 'revoked',
        ]));
        self::assertSame(['blocked' => true, 'sanction_ids' => [$single->id]], $this->sanctions($singleActor)->assertOk()->json('data.result'));
        $clearActor = $this->uuid();
        $this->inSchool($this->schoolB, fn () => Sanction::factory()->create([
            'school_id' => $this->schoolB, 'user_id' => $clearActor, 'kind' => 'teaching_suspension', 'status' => 'expired',
        ]));
        $this->inPlatform(fn () => Sanction::factory()->create([
            'school_id' => null, 'user_id' => $clearActor, 'kind' => 'platform_ban', 'status' => 'revoked',
        ]));
        self::assertSame(['blocked' => false, 'sanction_ids' => []], $this->sanctions($clearActor)->assertOk()->json('data.result'));
    }

    public function test_sanctions_check_cannot_supply_a_revisioned_snapshot_or_replay_boundary_for_legacy_grounds(): void
    {
        $actor = $this->uuid();
        $grounds = [];
        foreach ([[$this->schoolA, 'teaching_suspension'], [$this->schoolB, 'teaching_suspension'], [null, 'platform_ban']] as [$school, $kind]) {
            // Persisted pre-rollout grounds have no issued event to replay, but remain authoritative blockers.
            $grounds[] = $this->inScope($school === null ? 'platform' : 'school', $school,
                fn () => Sanction::factory()->create(['school_id' => $school, 'user_id' => $actor, 'kind' => $kind])->refresh());
        }
        $retired = $this->inSchool($this->schoolA, fn () => Sanction::factory()->create([
            'school_id' => $this->schoolA, 'user_id' => $actor, 'kind' => 'teaching_suspension', 'status' => 'revoked',
        ])->refresh());
        self::assertSame(1, $retired->revision);
        foreach ($grounds as $ground) {
            self::assertSame(1, $ground->revision);
        }
        $ids = array_map(static fn (Sanction $sanction): string => $sanction->id, $grounds);
        sort($ids);
        $response = $this->sanctions($actor)->assertOk();
        // This cross-school decision read omits terminal rows, per-ground facts and a source watermark.
        self::assertSame(['result' => ['blocked' => true, 'sanction_ids' => $ids]], $response->json('data'));
        self::assertNull($response->json('revision'));
        self::assertSame(0, DB::table('carrier_outbox')->count());
        self::assertSame(0, DB::table('mod_wire_commands')->count());
    }

    public function test_queries_require_a_known_bearer_and_the_exact_operation_grant(): void
    {
        foreach (['case-status/read' => ['subject_type' => 'report', 'subject_id' => $this->uuid()],
            'sanctions/check' => ['actor_id' => $this->uuid(), 'capability' => 'teaching']] as $path => $payload) {
            $this->wire($path, $payload, bearer: '')->assertUnauthorized();
            $this->wire($path, $payload, bearer: 'unknown')->assertUnauthorized();
            $this->wire($path, $payload, bearer: self::BEARER.'denied')->assertForbidden();
        }
    }

    public function test_unimplemented_capability_policies_fail_closed(): void
    {
        foreach (['publishing', 'messaging', 'marketplace'] as $capability) {
            $response = $this->wire('sanctions/check', ['actor_id' => $this->uuid(), 'capability' => $capability]);
            $response->assertStatus(503);
            self::assertSame('unavailable', $response->json('code'));
        }
    }

    public function test_malformed_queries_and_unsupported_tenant_scopes_are_rejected(): void
    {
        $this->caseStatus('user', $this->uuid())->assertStatus(422);
        $this->caseStatus('report', 'bad-id')->assertStatus(422);
        $this->wire('sanctions/check', ['actor_id' => 'bad-id', 'capability' => 'teaching'])->assertStatus(422);
        $this->wire('sanctions/check', ['actor_id' => $this->uuid(), 'capability' => 'unknown'])->assertStatus(422);
        foreach (['case-status/read' => ['subject_type' => 'listing', 'subject_id' => $this->uuid()],
            'sanctions/check' => ['actor_id' => $this->uuid(), 'capability' => 'teaching']] as $path => $payload) {
            $this->wire($path, $payload, scope: ['type' => 'ministry', 'owner' => 'moderation', 'id' => $this->uuid(), 'purpose' => 'query'])->assertStatus(422);
            $this->wire($path, $payload, scope: ['type' => 'platform', 'owner' => 'moderation', 'id' => $this->uuid(), 'purpose' => 'query'])->assertStatus(422);
        }
    }

    public function test_hold_reader_outage_is_unavailable_instead_of_an_inactive_case(): void
    {
        $reader = \Mockery::mock(ActiveComplaintReader::class);
        $reader->shouldReceive('isActive')->once()->andThrow(new RetentionHoldLookupFailed('hold reader unavailable'));
        $this->app->instance(ActiveComplaintReader::class, $reader);
        $response = $this->caseStatus('report', $this->uuid());
        $response->assertStatus(503);
        self::assertSame('unavailable', $response->json('code'));
    }

    private function caseStatus(string $type, string $id): TestResponse
    {
        return $this->wire('case-status/read', ['subject_type' => $type, 'subject_id' => $id]);
    }

    private function sanctions(string $actor): TestResponse
    {
        return $this->wire('sanctions/check', ['actor_id' => $actor, 'capability' => 'teaching']);
    }

    private function wire(string $path, array $payload, bool $platform = false, string $bearer = self::BEARER, ?array $scope = null): TestResponse
    {
        return $this->withToken($bearer)->postJson('/internal/v1/'.$path, [
            'operation_id' => $this->uuid(), 'correlation_id' => $this->uuid(), 'causation_id' => null, 'actor_credential' => null,
            'scope' => $scope ?? ['type' => $platform ? 'platform' : 'school', 'owner' => 'moderation',
                'id' => $platform ? null : $this->schoolA, 'purpose' => str_replace(['-', '/'], ['_', '.'], $path)],
            'reason' => null, 'payload' => $payload,
        ]);
    }
}
