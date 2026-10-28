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
            self::assertSame(1, $payload['sanction_revision']);
            self::assertSame($id, $v2->aggregate_id);
            self::assertSame(1, (int) $v2->aggregate_revision);
            self::assertNull($v1->aggregate_id);
            self::assertNull($v1->aggregate_revision);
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
        // v2 is the School staff-sanction consumer. v1 keeps the notification route and does not gain that subscriber.
        self::assertSame(['contingent.staff_sanctions'], app(EventRegistry::class)->definition('moderation.sanction.issued', 2)['subscribers']);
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
            self::assertSame(2, $payload['sanction_revision']);
            self::assertSame(2, (int) $v2->aggregate_revision);
            self::assertSame(2, (int) $this->event('moderation.sanction.revoked', 1, $id)->aggregate_revision);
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
            self::assertSame($expired ? 2 : 1, $payload['sanction_revision']);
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
                    self::assertSame(1, $sanction->revision);
                    self::assertSame(AppealStatus::UnderReview, Appeal::query()->findOrFail($appeal)->status);
                });
                self::assertSame(0, DB::table('carrier_outbox')->where('name', 'moderation.appeal.resolved')->count());
                self::assertSame([], $this->outbox('moderation.sanction.revoked'));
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
            'scope' => 'platform', 'kind' => 'platform_ban', 'sanction_status' => 'active', 'sanction_revision' => 1];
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

    public function test_direct_terminal_events_match_persisted_revision_and_repeated_edges_do_not_emit(): void
    {
        foreach ([[false, 'revoke'], [true, 'revoke'], [false, 'expire']] as [$platform, $verb]) {
            $id = $this->issue($platform, now()->subMinute()->toIso8601String());
            $edge = 'sanctions.'.$verb;
            $actor = $verb === 'expire' ? null : $this->reviewer;
            $this->scope($platform, fn () => app(SanctionProcess::class)->fire($edge, $id, [], $actor));
            $row = $this->event('moderation.sanction.'.($verb === 'expire' ? 'expired' : 'revoked'), 1, $id);
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $payload['sanction_revision']);
            self::assertSame($id, $row->aggregate_id);
            self::assertSame(2, (int) $row->aggregate_revision);
            self::assertSame($platform ? null : $this->schoolId, $payload['school_id']);
            self::assertSame($actor, $row->actor_id);
            $this->scope($platform, function () use ($id, $payload): void {
                $sanction = Sanction::query()->findOrFail($id);
                self::assertSame($payload['sanction_status'], $sanction->status->value);
                self::assertSame($payload['sanction_revision'], $sanction->revision);
            });
            $this->assertSchema($row);
            try {
                $this->scope($platform, fn () => app(SanctionProcess::class)->fire($edge, $id, [], $actor));
                self::fail('A terminal edge must not repeat.');
            } catch (LogicException) {
                self::assertSame(2, $this->scope($platform, fn () => Sanction::query()->findOrFail($id)->revision));
                self::assertSame($row->id, $this->event($row->name, 1, $id)->id);
            }
        }
    }

    public function test_terminal_event_failure_rolls_back_persisted_status_revision_and_audit(): void
    {
        foreach (['revoke' => 'revoked', 'expire' => 'expired'] as $verb => $status) {
            $id = $this->issue(endsAt: now()->subMinute()->toIso8601String());
            $name = 'moderation.sanction.'.$status;
            DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT p48_terminal_failure CHECK (name <> '{$name}')");
            try {
                try {
                    $this->scope(false, fn () => app(SanctionProcess::class)->fire('sanctions.'.$verb, $id, [], $verb === 'expire' ? null : $this->reviewer));
                    self::fail('Terminal outbox failure must abort the state transition.');
                } catch (QueryException) {
                    $this->scope(false, function () use ($id, $verb): void {
                        $sanction = Sanction::query()->findOrFail($id);
                        self::assertSame(SanctionStatus::Active, $sanction->status);
                        self::assertSame(1, $sanction->revision);
                        self::assertNull($sanction->revoked_at);
                        self::assertSame([], app(AuditReadFeed::class)->forAction('sanctions.'.$verb));
                    });
                    self::assertSame([], $this->outbox($name));
                }
            } finally {
                DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT p48_terminal_failure');
            }
        }
    }

    public function test_revision_is_maintained_by_the_database_and_metadata_writes_do_not_advance_it(): void
    {
        $id = $this->issue();
        $this->scope(false, function () use ($id): void {
            Sanction::query()->whereKey($id)->update(['reason' => 'corrected owner metadata']);
            self::assertSame(1, Sanction::query()->findOrFail($id)->revision);
            try {
                Sanction::query()->whereKey($id)->update(['revision' => 42]);
                self::fail('An arbitrary revision must be rejected.');
            } catch (QueryException) {
                self::assertSame(1, Sanction::query()->findOrFail($id)->revision);
            }
        });
        self::assertSame([], $this->outbox('moderation.sanction.revoked'));
    }

    public function test_denied_transition_does_not_advance_revision_or_publish_terminal_facts(): void
    {
        $id = $this->issue(endsAt: now()->subMinute()->toIso8601String());
        foreach ([['sanctions.revoke', $this->teacher], ['sanctions.expire', $this->reviewer]] as [$edge, $actor]) {
            try {
                $this->scope(false, fn () => app(SanctionProcess::class)->fire($edge, $id, [], $actor));
                self::fail('The existing policy or guard must reject this transition.');
            } catch (LogicException) {
                self::assertSame(1, $this->scope(false, fn () => Sanction::query()->findOrFail($id)->revision));
            }
        }
        self::assertSame([], $this->outbox('moderation.sanction.revoked'));
        self::assertSame([], $this->outbox('moderation.sanction.expired'));
    }

    public function test_contended_fsm_lock_can_retry_without_allocating_a_second_revision_or_event(): void
    {
        $id = $this->issue();
        $settings = DB::connection()->getConfig();
        self::assertSame('edufy_'.getenv('TEST_RUN_ID').'_test', $settings['database']);
        $other = new \PDO('pgsql:host='.$settings['host'].';port='.$settings['port'].';dbname='.$settings['database'],
            $settings['username'], $settings['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $lock = $other->prepare('SELECT id FROM moderation.mod_sanctions WHERE id = ? FOR UPDATE');
        $lock->execute([$id]);
        $previous = DB::selectOne('SHOW lock_timeout')->lock_timeout;
        DB::select("SELECT set_config('lock_timeout', '100ms', false)");
        try {
            try {
                $this->scope(false, fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $this->reviewer));
                self::fail('The other session must hold the FSM row lock.');
            } catch (QueryException $error) {
                self::assertSame('55P03', $error->errorInfo[0]);
                self::assertSame([], $this->outbox('moderation.sanction.revoked'));
            }
        } finally {
            $other->rollBack();
            DB::select("SELECT set_config('lock_timeout', ?, false)", [$previous]);
        }
        $this->scope(false, fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $this->reviewer));
        self::assertSame(2, $this->scope(false, fn () => Sanction::query()->findOrFail($id)->revision));
        self::assertSame(2, (int) $this->event('moderation.sanction.revoked', 1, $id)->aggregate_revision);
    }

    public function test_revision_migration_gives_legacy_rows_a_baseline_and_next_transition_persists_two(): void
    {
        $projection = require dirname(__DIR__, 3).'/database/migrations/2026_10_28_000000_create_sanction_projection_ledger.php';
        $projection->down();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_27_200000_add_sanction_revision.php';
        $migration->down();
        try {
            $active = $this->scope(false, fn () => Sanction::factory()->create([
                'school_id' => $this->schoolId, 'user_id' => $this->teacher, 'kind' => 'teaching_suspension',
            ]));
            $retired = $this->inPlatform(fn () => Sanction::factory()->create([
                'school_id' => null, 'kind' => 'platform_ban', 'status' => 'revoked',
            ]));
        } finally {
            $migration->up();
            $projection->up();
        }
        self::assertSame(1, $this->scope(false, fn () => $active->fresh()->revision));
        self::assertSame(1, $this->inPlatform(fn () => $retired->fresh()->revision));
        $this->scope(false, fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $active->id, [], $this->reviewer));
        self::assertSame(2, $this->scope(false, fn () => $active->fresh()->revision));
        self::assertSame(2, (int) $this->event('moderation.sanction.revoked', 1, $active->id)->aggregate_revision);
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
            'aggregate_id' => $row->aggregate_id, 'revision' => $row->aggregate_revision === null ? null : (int) $row->aggregate_revision, 'payload' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)];
        self::assertSame([], $catalog->validator()->validate($envelope,
            'https://contracts.edufy.internal/moderation/events/'.$row->name.'/v'.$row->schema_version.'.schema.json'));
    }
}
