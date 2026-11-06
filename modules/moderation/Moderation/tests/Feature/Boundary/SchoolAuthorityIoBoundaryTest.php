<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Ports\School\SchoolStaffDirectory;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Application\Processes\SanctionProcess;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Domain\Events\ModerationSanctionIssuedV2;
use Moderation\Infrastructure\Clients\School\HttpSchoolPermissionReader;
use Moderation\Infrastructure\Clients\School\HttpSchoolStaffDirectory;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real School HTTP/current membership and Moderation FSM/PG16. Seeded roles are explicit fixtures, not production principal/policy admission. */
final class SchoolAuthorityIoBoundaryTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const PERMISSION = 'app.contingent.vetting.review';

    private OwnerApplications $owners;

    private string $school;

    private string $actor;

    private string $target;

    private HttpSchoolPermissionReader $permissions;

    private HttpSchoolStaffDirectory $staff;

    private array $history = [];

    private ?\Closure $afterOwnerResponse = null;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('moderation_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertFalse(class_exists('Contingent\\Domain\\Models\\SchoolStaff'));
        $this->owners = new OwnerApplications;
        $this->school = (string) Str::uuid7();
        [$this->actor, $this->target] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->membership('director', true);
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('school', [['caller' => 'moderation', 'sha256' => hash('sha256', $secret),
            'testing' => true, 'operations' => ['school.actor_context.resolve', 'school.audience.resolve']]]);
        $stack = HandlerStack::create();
        $stack->push(Middleware::history($this->history));
        $stack->push(Middleware::tap(function (): void {
            self::assertSame(0, DB::transactionLevel(), 'Every owner request must precede local SQL.');
        }));
        $stack->push(Middleware::mapResponse(function ($response) {
            $change = $this->afterOwnerResponse;
            $this->afterOwnerResponse = null;
            $change?->__invoke();

            return $response;
        }));
        $client = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('moderation', 'school', $url, $secret, true), ['connect' => 0.2, 'default' => 5],
            new Client(['handler' => $stack]));
        $this->permissions = new HttpSchoolPermissionReader($client, app(TenantContext::class));
        $this->staff = new HttpSchoolStaffDirectory($client, app(TenantContext::class));
        $this->app->instance(SchoolPermissionReader::class, $this->permissions);
        $this->app->instance(SchoolStaffDirectory::class, $this->staff);
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_current_school_facts_follow_demotion_revocation_regrant_and_outage(): void
    {
        self::assertNotNull($this->read('role'));
        self::assertSame([$this->actor], $this->read('audience'));
        self::assertTrue($this->read('staff'));
        self::assertNull($this->scope(fn () => $this->permissions->roleFor($this->target, self::PERMISSION)));
        $foreign = (string) Str::uuid7();
        self::assertSame([], app(TenantContext::class)->runFor(new TenantKey('school', $foreign),
            fn () => $this->permissions->actorIdsFor(self::PERMISSION)));

        $this->membership('teacher', true);
        self::assertNull($this->read('role'));
        self::assertSame([], $this->read('audience'));
        self::assertTrue($this->read('staff'));
        $this->membership('director', false);
        self::assertNull($this->read('role'));
        self::assertSame([], $this->read('audience'));
        self::assertFalse($this->read('staff'));
        $this->membership('admin', true);
        self::assertNotNull($this->read('role'));
        self::assertSame([$this->actor], $this->read('audience'));
        self::assertTrue($this->read('staff'));

        $this->owners->stop();
        foreach (['role', 'audience', 'staff'] as $port) {
            $before = count($this->history);
            $this->unavailable(fn () => $this->read($port));
            self::assertCount($before + 1, $this->history);
        }
    }

    public function test_real_transactions_and_savepoints_refuse_all_school_reads_before_http(): void
    {
        foreach (['role', 'audience', 'staff'] as $port) {
            foreach ([1, 2] as $depth) {
                $this->unavailable(fn () => DB::transaction(function () use ($port, $depth): mixed {
                    $read = fn () => $this->read($port);

                    return $depth === 2 ? DB::transaction($read) : $read();
                }), 'owner_io_requires_no_transaction');
                self::assertSame(0, DB::transactionLevel());
                self::assertSame([], $this->history);
            }
        }
        self::assertNotNull($this->read('role'));
        self::assertSame([$this->actor], $this->read('audience'));
        self::assertTrue($this->read('staff'));
        self::assertCount(3, $this->history);
    }

    public function test_prepared_complaint_nested_issue_revoke_and_replay_use_current_owner_facts(): void
    {
        $this->scope(function (): void {
            $complaints = app(ComplaintProcess::class);
            $id = $complaints->report(['school_id' => $this->school, 'reportable_type' => 'users',
                'reportable_id' => $this->target, 'reason' => 'other'], $this->actor);
            self::assertSame('in_review', $complaints->fire('sanctions.take_in_review', $id, [], $this->actor));
            self::assertSame('resolved', $complaints->fire('sanctions.resolve_with_sanction', $id,
                ['user_id' => $this->target, 'kind' => 'teaching_suspension'], $this->actor));
            $sanction = Sanction::query()->where('report_id', $id)->sole();
            self::assertSame($this->actor, $sanction->issued_by);
            self::assertSame($this->school, $sanction->school_id);
            self::assertSame(1, $sanction->revision);
            self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.sanction.issued')->where('schema_version', 2)->count());
            self::assertSame('revoked', app(SanctionProcess::class)->fire('sanctions.revoke', $sanction->id, [], $this->actor));
            self::assertSame(2, $sanction->fresh()->revision);
            $before = $this->snapshot();
            $this->rejected(fn () => $complaints->fire('sanctions.resolve_with_sanction', $id,
                ['user_id' => $this->target, 'kind' => 'teaching_suspension'], $this->actor));
            $this->rejected(fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $sanction->id, [], $this->actor));
            self::assertSame($before, $this->snapshot());
            self::assertSame(0, DB::transactionLevel());
        });
    }

    public function test_unprepared_native_fsm_still_refuses_owner_io_without_local_effects(): void
    {
        $this->scope(function (): void {
            $report = Report::factory()->create(['school_id' => $this->school, 'reportable_id' => $this->target,
                'status' => 'resolved', 'resolution' => 'sanction']);
            $sanction = Sanction::factory()->create(['school_id' => $this->school, 'user_id' => $this->target,
                'issued_by' => $this->actor, 'report_id' => $report->id, 'kind' => 'teaching_suspension']);
            $before = $this->snapshot();
            $requests = count($this->history);
            $machines = app(StateMachinePort::class);
            $operations = [
                fn () => $machines->create('sanctions.report', 'mod_complaint', ['school_id' => $this->school,
                    'reportable_type' => 'users', 'reportable_id' => $this->target, 'reason' => 'other'], $this->actor),
                fn () => $machines->create('sanctions.issue', 'mod_sanction', ['school_id' => $this->school, 'user_id' => $this->target,
                    'report_id' => $report->id, 'kind' => 'teaching_suspension'], $this->actor),
                fn () => $machines->fire('sanctions.revoke', 'mod_sanction', $sanction->id, $this->actor, ['_actor_id' => $this->actor]),
            ];
            foreach ($operations as $operation) {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $this->unavailable($operation, 'owner_io_requires_no_transaction');
                    self::assertSame(0, DB::transactionLevel());
                    self::assertSame($before, $this->snapshot());
                    self::assertCount($requests, $this->history);
                }
            }
        });
        self::assertSame([$this->actor], $this->read('audience'));
        self::assertTrue($this->read('staff'));
    }

    public function test_issue_denies_wrong_school_target_actor_demoted_revoked_and_unavailable_facts(): void
    {
        $this->scope(function (): void {
            $report = $this->resolvedReport();
            $body = $this->issueBody($report);
            $before = $this->snapshot();
            $missingSchool = $body;
            unset($missingSchool['school_id']);
            $requests = count($this->history);
            $this->rejected(fn () => app(SanctionProcess::class)->issue($missingSchool, $this->actor));
            $this->rejected(fn () => app(ComplaintProcess::class)->report(['reportable_type' => 'users',
                'reportable_id' => $this->target, 'reason' => 'other'], $this->actor));
            self::assertCount($requests, $this->history);
            foreach ([['school_id' => (string) Str::uuid7()], ['user_id' => $this->actor], ['issued_by' => $this->target]] as $change) {
                $requests = count($this->history);
                $this->rejected(fn () => app(SanctionProcess::class)->issue([...$body, ...$change], $this->actor));
                self::assertCount($requests, $this->history);
            }
            $this->rejected(fn () => app(SanctionProcess::class)->issue($body, $this->target));
            $this->membership('teacher', true);
            $this->rejected(fn () => app(SanctionProcess::class)->issue($body, $this->actor));
            $this->membership('director', false);
            $this->rejected(fn () => app(SanctionProcess::class)->issue($body, $this->actor));
            self::assertSame($before, $this->snapshot());
            $this->membership('director', true);
            $id = app(SanctionProcess::class)->issue($body, $this->actor);
            self::assertSame($this->actor, Sanction::query()->findOrFail($id)->issued_by);
            $this->owners->stop();
            $before = $this->snapshot();
            $this->rejected(fn () => app(SanctionProcess::class)->fire('sanctions.revoke', $id, [], $this->actor));
            $this->rejected(fn () => app(SanctionProcess::class)->issue($body, $this->actor));
            self::assertSame($before, $this->snapshot());
        });
    }

    public function test_process_entrypoints_refuse_ambient_and_nested_transactions_before_preflight(): void
    {
        $this->scope(function (): void {
            $report = $this->resolvedReport();
            foreach ([1, 2] as $depth) {
                $before = $this->snapshot();
                $this->rejected(fn () => DB::transaction(function () use ($depth, $report): mixed {
                    $issue = fn () => app(SanctionProcess::class)->issue($this->issueBody($report), $this->actor);

                    return $depth === 2 ? DB::transaction($issue) : $issue();
                }));
                self::assertSame([], $this->history);
                self::assertSame($before, $this->snapshot());
                self::assertSame(0, DB::transactionLevel());
            }
            self::assertNotEmpty(app(SanctionProcess::class)->issue($this->issueBody($report), $this->actor));
        });
    }

    public function test_local_subject_changes_during_real_owner_preflight_invalidate_the_observation(): void
    {
        $this->scope(function (): void {
            foreach ([['reportable_id' => $this->actor], ['resolution' => 'none'], ['updated_at' => now()->addDay()]] as $change) {
                $report = $this->resolvedReport();
                $count = Sanction::query()->count();
                $this->afterOwnerResponse = fn () => Report::query()->whereKey($report->id)->update($change);
                $this->rejected(fn () => app(SanctionProcess::class)->issue($this->issueBody($report), $this->actor));
                self::assertSame($count, Sanction::query()->count());
                self::assertSame([], app(AuditReadFeed::class)->forAction('sanctions.issue'));
            }
        });
    }

    public function test_actor_payload_and_operation_changes_after_preflight_cannot_reuse_authority(): void
    {
        $this->scope(function (): void {
            $report = $this->resolvedReport();
            $native = app(StateMachinePort::class);
            foreach (['actor', 'payload'] as $change) {
                $before = $this->snapshot();
                $machines = Mockery::mock(StateMachinePort::class);
                $machines->shouldReceive('create')->once()->andReturnUsing(function ($edge, $subjectType, $payload, $actorId) use ($native, $change): string {
                    return $native->create($edge, $subjectType, $change === 'payload' ? [...$payload, 'reason' => 'changed after preflight'] : $payload,
                        $change === 'actor' ? $this->target : $actorId);
                });
                $this->rejected(fn () => (new SanctionProcess($machines))->issue($this->issueBody($report), $this->actor));
                self::assertSame($before, $this->snapshot());
            }
            $report = Report::factory()->create(['school_id' => $this->school, 'reportable_id' => $this->target,
                'status' => 'in_review', 'resolution' => null]);
            $before = $this->snapshot();
            $machines = Mockery::mock(StateMachinePort::class);
            $machines->shouldReceive('fire')->once()->andReturnUsing(fn ($edge, $subjectType, $subjectId, $actorId, $payload): string =>
                $native->fire('sanctions.dismiss', $subjectType, $subjectId, $actorId, $payload));
            $this->rejected(fn () => (new ComplaintProcess($machines))->fire('sanctions.resolve_no_sanction', $report->id, [], $this->actor));
            self::assertSame($before, $this->snapshot());
            // Every failed callback cleared its observation; a fresh legitimate command still succeeds.
            self::assertSame('resolved', app(ComplaintProcess::class)->fire('sanctions.resolve_no_sanction', $report->id, [], $this->actor));
        });
    }

    public function test_nested_issue_outbox_failure_rolls_back_report_sanction_and_audit_then_retries_fresh(): void
    {
        $this->scope(function (): void {
            $report = Report::factory()->create(['school_id' => $this->school, 'reportable_id' => $this->target,
                'status' => 'in_review', 'resolution' => null]);
            $before = $this->snapshot();
            $events = app(EventBus::class);
            $fault = Mockery::mock(EventBus::class);
            $fault->shouldReceive('publish')->andReturnUsing(function ($event) use ($events) {
                if ($event instanceof ModerationSanctionIssuedV2) {
                    throw new \RuntimeException('Explicit local outbox failure fixture');
                }

                return $events->publish($event);
            });
            $this->app->instance(EventBus::class, $fault);
            try {
                app(ComplaintProcess::class)->fire('sanctions.resolve_with_sanction', $report->id,
                    ['kind' => 'teaching_suspension', 'user_id' => $this->target], $this->actor);
                self::fail('Expected the local outbox fault');
            } catch (\RuntimeException $error) {
                self::assertSame('Explicit local outbox failure fixture', $error->getMessage());
            } finally {
                $this->app->instance(EventBus::class, $events);
            }
            self::assertSame($before, $this->snapshot());
            self::assertSame('resolved', app(ComplaintProcess::class)->fire('sanctions.resolve_with_sanction', $report->id,
                ['kind' => 'teaching_suspension', 'user_id' => $this->target], $this->actor));
            self::assertSame(1, Sanction::query()->where('report_id', $report->id)->count());
        });
    }

    private function resolvedReport(): Report
    {
        return Report::factory()->create(['school_id' => $this->school, 'reportable_id' => $this->target,
            'status' => 'resolved', 'resolution' => 'sanction']);
    }

    private function issueBody(Report $report): array
    {
        return ['school_id' => $this->school, 'user_id' => $this->target,
            'report_id' => $report->id, 'kind' => 'teaching_suspension'];
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected current admission or local binding rejection');
        } catch (CapabilityUnavailable|LogicException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    private function snapshot(): array
    {
        return ['reports' => Report::query()->orderBy('id')->get()->map->getAttributes()->all(),
            'sanctions' => Sanction::query()->orderBy('id')->get()->map->getAttributes()->all(),
            'outbox' => DB::table('carrier_outbox')->count(),
            'audit' => json_decode(json_encode(array_map(fn (string $action): array => app(AuditReadFeed::class)->forAction($action),
                ['sanctions.report', 'sanctions.issue', 'sanctions.revoke']), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)];
    }

    private function membership(string $position, bool $active): void
    {
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/manual-crisis.php',
            ['school' => $this->school, 'staff' => [['id' => $this->actor, 'position' => $position, 'active' => $active],
                ['id' => $this->target, 'position' => 'teacher', 'active' => true]]]);
    }

    private function read(string $port): mixed
    {
        return $this->scope(fn () => match ($port) {
            'role' => $this->permissions->roleFor($this->actor, self::PERMISSION),
            'audience' => $this->permissions->actorIdsFor(self::PERMISSION),
            'staff' => $this->staff->isStaff($this->actor),
        });
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function unavailable(callable $operation, ?string $reason = null): void
    {
        try {
            $operation();
            self::fail('Expected unavailable School authority');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school', $error->owner);
            if ($reason !== null) {
                self::assertSame($reason, $error->reason);
            }
        }
    }
}
