<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\CommittedDatabase;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Processes\AppealProcess;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Enums\AppealStatus;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Events\ModerationSanctionIssued;
use Moderation\Domain\Events\ModerationSanctionIssuedV2;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

final class SanctionEventsV2Test extends TestCase
{
    use CommittedDatabase, ModerationTestSupport;

    private string $schoolId;

    private string $teacher;

    private string $issuer;

    private string $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scriptOwners();
        $this->schoolId = $this->uuid();
        $this->teacher = $this->uuid();
        $this->issuer = $this->uuid();
        $this->reviewer = $this->uuid();
        $this->school->addStaff($this->schoolId, $this->teacher)->addReviewer($this->schoolId, $this->issuer);
        $this->school->platformModerators = [$this->issuer, $this->reviewer];
        $this->policy('school', $this->schoolId);
        $this->policy('platform', null);
    }

    public function test_named_issue_publishes_both_versions_with_canonical_school_and_platform_facts(): void
    {
        foreach ([false, true] as $platform) {
            $id = $this->issue($platform);
            $v1 = $this->event('moderation.sanction.issued', 1, $id);
            $v2 = $this->event('moderation.sanction.issued', 2, $id);
            $payload = json_decode($v2->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($this->teacher, $payload['user_id']);
            self::assertSame($platform ? null : $this->schoolId, $payload['school_id']);
            self::assertSame($platform ? 'platform' : 'school', $payload['scope']);
            self::assertSame($platform ? 'platform_ban' : 'teaching_suspension', $payload['kind']);
            self::assertSame('active', $payload['sanction_status']);
            self::assertSame($payload['scope'], $v2->origin_scope_type);
            self::assertSame($payload['school_id'], $v2->origin_scope_id);
            self::assertNotSame($v1->id, $v2->id);
            $expected = ['sanction_id' => $id, 'user_id' => $this->teacher, 'kind' => $payload['kind']];
            if (! $platform) {
                $expected['school_id'] = $this->schoolId;
            }
            self::assertEquals($expected, json_decode($v1->payload, true, flags: JSON_THROW_ON_ERROR));
            $this->assertSchema($v1);
            $this->assertSchema($v2);
        }
        // The new version has no duplicate notification subscription or consumer cutover.
        self::assertSame([], app(EventRegistry::class)->definition('moderation.sanction.issued', 2)['subscribers']);
        self::assertSame(['notify.route_event'], app(EventRegistry::class)->definition('moderation.sanction.issued', 1)['subscribers']);
    }

    public function test_overturn_publishes_revoked_facts_after_the_nested_named_transition_in_both_scopes(): void
    {
        foreach ([false, true] as $platform) {
            $id = $this->issue($platform);
            $appeal = $this->underReview($id, $platform);
            $this->scope($platform, function () use ($appeal, $id): void {
                app(AppealProcess::class)->fire('sanctions.appeal_overturn', $appeal, [], $this->reviewer);
                self::assertSame(SanctionStatus::Revoked, Sanction::query()->findOrFail($id)->status);
                self::assertSame(AppealStatus::Overturned, Appeal::query()->findOrFail($appeal)->status);
            });
            $v1 = $this->event('moderation.appeal.resolved', 1, $id);
            $v2 = $this->event('moderation.appeal.resolved', 2, $id);
            $payload = json_decode($v2->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('overturned', $payload['status']);
            self::assertSame('revoked', $payload['sanction_status']);
            self::assertSame($appeal, $payload['appeal_id']);
            self::assertSame($this->teacher, $payload['user_id']);
            self::assertSame($platform ? null : $this->schoolId, $payload['school_id']);
            self::assertSame($platform ? 'platform' : 'school', $payload['scope']);
            self::assertEquals(['appeal_id' => $appeal, 'sanction_id' => $id, 'user_id' => $this->teacher, 'status' => 'overturned'],
                json_decode($v1->payload, true, flags: JSON_THROW_ON_ERROR));
            $this->assertSchema($v1);
            $this->assertSchema($v2);
        }
        self::assertTrue($this->school->active($this->schoolId, $this->teacher));
    }

    public function test_uphold_keeps_the_current_active_or_expired_sanction_status(): void
    {
        foreach ([false, true] as $expired) {
            $id = $this->issue(endsAt: $expired ? now()->subMinute()->toIso8601String() : null);
            $this->scope(false, function () use ($id, $expired): void {
                if ($expired) {
                    app(SanctionProcess::class)->fire('sanctions.expire', $id, [], null);
                }
            });
            $appeal = $this->underReview($id);
            $before = $this->school->active($this->schoolId, $this->teacher);
            $this->scope(false, fn () => app(AppealProcess::class)->fire('sanctions.appeal_uphold', $appeal, [], $this->reviewer));
            $payload = json_decode($this->event('moderation.appeal.resolved', 2, $id)->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('upheld', $payload['status']);
            self::assertSame($expired ? 'expired' : 'active', $payload['sanction_status']);
            self::assertSame($before, $this->school->active($this->schoolId, $this->teacher));
            $this->assertSchema($this->event('moderation.appeal.resolved', 2, $id));
        }
    }

    public function test_v2_outbox_failure_rolls_back_issuance_v1_and_local_audit(): void
    {
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT p48_issue_v2_failure CHECK (name <> 'moderation.sanction.issued' OR schema_version <> 2)");
        try {
            try {
                $this->issue();
                self::fail('The injected v2 insert must fail.');
            } catch (QueryException) {
                self::assertSame(0, $this->scope(false, fn () => Sanction::query()->count()));
                self::assertSame(0, DB::table('carrier_outbox')->where('name', 'moderation.sanction.issued')->count());
                self::assertSame([], $this->scope(false, fn () => app(AuditReadFeed::class)->forAction('sanctions.issue')));
            }
        } finally {
            DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT p48_issue_v2_failure');
        }
    }

    public function test_v2_outbox_failure_rolls_back_the_appeal_nested_revoke_and_both_event_versions(): void
    {
        $id = $this->issue();
        $appeal = $this->underReview($id);
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT p48_appeal_v2_failure CHECK (name <> 'moderation.appeal.resolved' OR schema_version <> 2)");
        try {
            try {
                $this->scope(false, fn () => app(AppealProcess::class)->fire('sanctions.appeal_overturn', $appeal, [], $this->reviewer));
                self::fail('The injected v2 insert must fail.');
            } catch (QueryException) {
                $this->scope(false, function () use ($id, $appeal): void {
                    $sanction = Sanction::query()->findOrFail($id);
                    self::assertSame(SanctionStatus::Active, $sanction->status);
                    self::assertNull($sanction->revoked_at);
                    self::assertSame(AppealStatus::UnderReview, Appeal::query()->findOrFail($appeal)->status);
                });
                self::assertSame(0, DB::table('carrier_outbox')->where('name', 'moderation.appeal.resolved')->count());
                self::assertSame([], $this->scope(false, fn () => app(AuditReadFeed::class)->forAction('sanctions.revoke')));
                self::assertSame([], $this->scope(false, fn () => app(AuditReadFeed::class)->forAction('sanctions.appeal_overturn')));
            }
        } finally {
            DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT p48_appeal_v2_failure');
        }
    }

    public function test_direct_revoke_and_expiry_do_not_masquerade_as_prescreen_verdict_events(): void
    {
        foreach (['sanctions.revoke', 'sanctions.expire'] as $edge) {
            $id = $this->issue(endsAt: now()->subMinute()->toIso8601String());
            $this->scope(false, fn () => app(SanctionProcess::class)->fire($edge, $id, [], $edge === 'sanctions.expire' ? null : $this->reviewer));
        }
        self::assertSame([], $this->outbox('moderation.verdict.revoked'));
        self::assertSame([], $this->outbox('moderation.appeal.resolved'));
    }

    public function test_nullable_v2_school_is_still_required_and_does_not_weaken_legacy_validation(): void
    {
        $payload = ['sanction_id' => $this->uuid(), 'user_id' => $this->teacher, 'school_id' => null,
            'scope' => 'platform', 'kind' => 'platform_ban', 'sanction_status' => 'active'];
        $this->inPlatform(function () use ($payload): void {
            $tenant = app(TenantContext::class);
            $registry = app(EventRegistry::class);
            self::assertNull((new ModerationSanctionIssuedV2($tenant, $registry, $payload))->jsonSerialize()['payload']['school_id']);
            $missing = $payload;
            unset($missing['school_id']);
            foreach ([$missing, [...$payload, 'school_id' => 123], [...$payload, 'school_id' => 'invalid']] as $invalid) {
                try {
                    new ModerationSanctionIssuedV2($tenant, $registry, $invalid);
                    self::fail('Invalid v2 payload must be rejected.');
                } catch (LogicException) {
                    self::assertTrue(true);
                }
            }
            try {
                new ModerationSanctionIssued($tenant, $registry, [
                    'sanction_id' => $payload['sanction_id'], 'user_id' => $this->teacher, 'kind' => 'platform_ban', 'school_id' => null,
                ]);
                self::fail('Legacy nullable behavior must remain unchanged.');
            } catch (LogicException) {
                self::assertTrue(true);
            }
        });
    }

    public function test_overturn_of_an_expired_sanction_cannot_publish_a_false_resolution(): void
    {
        $id = $this->issue(endsAt: now()->subMinute()->toIso8601String());
        $this->scope(false, fn () => app(SanctionProcess::class)->fire('sanctions.expire', $id, [], null));
        $appeal = $this->underReview($id);
        try {
            $this->scope(false, fn () => app(AppealProcess::class)->fire('sanctions.appeal_overturn', $appeal, [], $this->reviewer));
            self::fail('Existing revoke edge accepts only active sanctions.');
        } catch (LogicException) {
            $this->scope(false, function () use ($id, $appeal): void {
                self::assertSame(SanctionStatus::Expired, Sanction::query()->findOrFail($id)->status);
                self::assertSame(AppealStatus::UnderReview, Appeal::query()->findOrFail($appeal)->status);
            });
            self::assertSame([], $this->outbox('moderation.appeal.resolved'));
            self::assertSame([], $this->outbox('moderation.verdict.revoked'));
        }
    }

    public function test_issuer_cannot_resolve_own_appeal_and_emits_neither_version(): void
    {
        $id = $this->issue();
        $appeal = $this->underReview($id);
        try {
            $this->scope(false, fn () => app(AppealProcess::class)->fire('sanctions.appeal_overturn', $appeal, [], $this->issuer));
            self::fail('The issuer cannot review their own sanction, even with a platform role.');
        } catch (LogicException) {
            self::assertSame([], $this->outbox('moderation.appeal.resolved'));
            $this->scope(false, fn () => self::assertSame(SanctionStatus::Active, Sanction::query()->findOrFail($id)->status));
        }
    }

    private function issue(bool $platform = false, ?string $endsAt = null): string
    {
        return $this->scope($platform, function () use ($platform, $endsAt): string {
            $school = $platform ? null : $this->schoolId;
            $report = Report::factory()->create(['school_id' => $school, 'reportable_id' => $this->teacher, 'status' => 'resolved', 'resolution' => 'sanction']);

            return app(SanctionProcess::class)->issue([
                'school_id' => $school, 'user_id' => $this->teacher, 'report_id' => $report->id,
                'kind' => $platform ? 'platform_ban' : 'teaching_suspension', 'ends_at' => $endsAt,
            ], $this->issuer);
        });
    }

    private function underReview(string $sanction, bool $platform = false): string
    {
        return $this->scope($platform, function () use ($sanction): string {
            $id = app(AppealProcess::class)->submit(['sanction_id' => $sanction], $this->teacher);
            app(AppealProcess::class)->fire('sanctions.appeal_take_in_review', $id, [], $this->reviewer);

            return $id;
        });
    }

    private function scope(bool $platform, callable $operation): mixed
    {
        return $platform ? $this->inPlatform($operation) : $this->inSchool($this->schoolId, $operation);
    }

    private function event(string $name, int $version, string $sanction): object
    {
        $rows = DB::table('carrier_outbox')->where('name', $name)->where('schema_version', $version)
            ->where('payload->sanction_id', $sanction)->get();
        self::assertCount(1, $rows);

        return $rows->first();
    }

    private function assertSchema(object $row): void
    {
        $catalog = new ContractCatalog(dirname(__DIR__, 6).'/contracts');
        $envelope = ['event_id' => $row->id, 'name' => $row->name, 'version' => (int) $row->schema_version,
            'producer' => 'moderation', 'occurred_at' => (new \DateTimeImmutable($row->occurred_at))->format(DATE_ATOM),
            'correlation_id' => null, 'causation_id' => null,
            'scope' => ['type' => $row->origin_scope_type, 'owner' => 'moderation', 'id' => $row->origin_scope_id, 'purpose' => 'sanctions.event'],
            'aggregate_id' => null, 'revision' => null, 'payload' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)];
        self::assertSame([], $catalog->validator()->validate($envelope,
            'https://contracts.edufy.internal/moderation/events/'.$row->name.'/v'.$row->schema_version.'.schema.json'));
    }
}
