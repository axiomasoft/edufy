<?php

declare(strict_types=1);

namespace Clubs\Tests\Feature\Membership;

use Closure;
use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Fsm\Guards\ClubMembershipGuard;
use Clubs\Domain\Fsm\Policies\ClubMembershipPolicy;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Clients\Identity\IdentityPrincipals;
use Clubs\Infrastructure\Vetting\ClubLeadershipReader;
use Clubs\Tests\Support\OwnerDoubles;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/Support/functions.php';
require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

#[Group('k1-real')]
final class ClubMembershipIoTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerDoubles $facts;

    private Club $club;

    private ClubStaff $staff;

    private ClubStaffVerification $verification;

    private array $accounts;

    private ?bool $minor = true;

    private ?Closure $onOwner = null;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        $this->facts = OwnerDoubles::bind();
        $this->facts->settings = ['clubs.student_self_enroll' => true, 'clubs.enrollment_parent_approval' => true];
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->accounts = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->facts->linkParent($this->accounts[1], $this->accounts[0]);
        $this->platform(function (): void {
            $this->club = Club::factory()->create();
            $this->staff = ClubStaff::factory()->create(['club_id' => $this->club->id, 'school_id' => null, 'user_id' => $this->accounts[2]]);
            $this->verification = ClubStaffVerification::factory()->create(['club_staff_id' => $this->staff->id, 'status' => 'approved']);
            $this->staff->forceFill(['verification_id' => $this->verification->id])->save();
        });
        $parents = Mockery::mock(ParentRelationshipReader::class);
        $parents->shouldReceive('childrenAmong')->andReturnUsing(function (string $parent, array $students): array {
            $this->observed('children');

            return $this->facts->childrenAmong($parent, $students);
        });
        $parents->shouldReceive('parentsForStudents')->andReturnUsing(function (array $students): array {
            $this->observed('parents');

            return $this->facts->parentsForStudents($students);
        });
        $settings = Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->andReturnUsing(function (string $key, array $scope): mixed {
            self::assertSame($this->club->school_id === null ? [] : ['school' => $this->club->school_id], $scope);
            $this->observed($key);

            return $this->facts->settings[$key] ?? null;
        });
        $ages = Mockery::mock(StudentAgeReader::class);
        $ages->shouldReceive('isMinor')->andReturnUsing(function (string $student): ?bool {
            self::assertSame($this->accounts[0], $student);
            $this->observed('minor');

            return $this->minor;
        });
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->andReturnUsing(function (string $actor, string $club): bool {
            $allowed = (new ClubLeadershipReader)->canLead($actor, $club);
            $this->observed('leader');

            return $allowed;
        });
        foreach ([ParentRelationshipReader::class => $parents, SettingsPort::class => $settings, StudentAgeReader::class => $ages, ClubLeadership::class => $leadership] as $port => $double) {
            app()->instance($port, $double);
        }
    }

    protected function tearDown(): void
    {
        clubsOwnerRestore();
        parent::tearDown();
    }

    public function test_all_interactive_paths_observe_outside_transactions_and_keep_named_edges(): void
    {
        $this->platform(function (): void {
            $service = app(ClubMembershipService::class);
            $id = $this->request();
            $this->deny(fn () => $service->activate($id, $this->accounts[2]));
            $service->recordParentApproval($id, $this->accounts[1]);
            $service->activate($id, $this->accounts[2]);
            self::assertNull(ClubMember::query()->findOrFail($id)->school_id);
            $service->leave($id, $this->accounts[1]);
            self::assertSame('left', ClubMember::query()->findOrFail($id)->status->value);
            $id = $this->request(parent: true);
            $service->withdraw($id, $this->accounts[1]);
            $id = $this->request(parent: true);
            $service->reject($id, $this->accounts[2], 'rejected');
            $id = $this->request(parent: true);
            $service->remove($id, $this->accounts[2], 'removed');
            self::assertSame('removed', ClubMember::query()->findOrFail($id)->status->value);
            self::assertSame(9, DB::table('carrier_outbox')->where('name', 'clubs.membership.changed')->count());
            self::assertSame(1, $this->auditCount('club.parent_approved'));
        });
        self::assertContains('children', $this->calls);
        self::assertContains('parents', $this->calls);
        self::assertContains('minor', $this->calls);
        self::assertContains('leader', $this->calls);
    }

    public static function interactivePaths(): array
    {
        return array_combine(['request', 'activate', 'reject', 'withdraw', 'leave', 'remove', 'recordParentApproval'], array_map(fn ($v) => [$v], ['request', 'activate', 'reject', 'withdraw', 'leave', 'remove', 'recordParentApproval']));
    }

    #[DataProvider('interactivePaths')]
    public function test_ambient_transactions_are_refused_before_any_owner_call(string $method): void
    {
        $this->platform(function () use ($method): void {
            $id = $this->pending();
            $service = app(ClubMembershipService::class);
            $this->calls = [];
            DB::transaction(function () use ($method, $id, $service): void {
                $this->deny(fn () => $method === 'request'
                    ? $service->request($this->club->id, $this->accounts[0], $this->accounts[1])
                    : $service->{$method}($id, $this->accounts[1]));
            });
            self::assertSame([], $this->calls);
            self::assertSame('pending', ClubMember::query()->findOrFail($id)->status->value);
            self::assertSame(0, DB::table('carrier_outbox')->count());
        });
    }

    public static function bindings(): array
    {
        $names = ['student', 'club', 'school', 'status', 'creator', 'approval', 'club_school', 'club_active', 'club_capacity', 'staff_active', 'verification', 'verification_status', 'tenant'];

        return array_combine($names, array_map(fn ($v) => [$v], $names));
    }

    #[DataProvider('bindings')]
    public function test_changed_local_bindings_cannot_spend_the_previous_owner_observation(string $binding): void
    {
        $this->platform(function () use ($binding): void {
            $id = $this->pending();
            $context = app(TenantContext::class);
            $other = Club::factory()->create();
            $this->onOwner = function (string $call) use ($binding, $id, $other): void {
                if ($call !== 'leader') {
                    return;
                }
                $this->onOwner = null;
                if ($binding === 'tenant') {
                    $context = Mockery::mock(TenantContext::class);
                    $context->shouldReceive('key')->andReturn(new TenantKey('school', $this->facts->school()->id));
                    app()->instance(TenantContext::class, $context);

                    return;
                }
                [$table, $row, $values] = match ($binding) {
                    'student' => ['org_club_members', $id, ['student_id' => $this->accounts[3]]],
                    'club' => ['org_club_members', $id, ['club_id' => $other->id]],
                    'school' => ['org_club_members', $id, ['school_id' => $this->facts->school()->id]],
                    'status' => ['org_club_members', $id, ['status' => 'left']],
                    'creator' => ['org_club_members', $id, ['created_by' => $this->accounts[3]]],
                    'approval' => ['org_club_members', $id, ['parent_approved_by' => $this->accounts[4], 'parent_approved_at' => '2026-01-01T00:00:00Z']],
                    'club_school' => ['org_clubs', $this->club->id, ['school_id' => $this->facts->school()->id]],
                    'club_active' => ['org_clubs', $this->club->id, ['is_active' => false]],
                    'club_capacity' => ['org_clubs', $this->club->id, ['capacity' => 20]],
                    'staff_active' => ['org_club_staff', $this->staff->id, ['is_active' => false, 'ended_at' => '2026-01-01']],
                    'verification' => ['org_club_staff', $this->staff->id, ['verification_id' => null]],
                    'verification_status' => ['org_club_staff_verifications', $this->verification->id, ['status' => 'rejected']],
                };
                $pdo = $this->independent();
                $set = implode(', ', array_map(fn ($key) => '"'.$key.'" = ?', array_keys($values)));
                $pdo->prepare('UPDATE school.'.$table.' SET '.$set.' WHERE id = ?')->execute([...array_values(array_map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $values)), $row]);
            };
            $this->deny(fn () => app(ClubMembershipService::class)->activate($id, $this->accounts[2]));
            app()->instance(TenantContext::class, $context);
            self::assertSame(0, DB::table('carrier_outbox')->count());
            self::assertSame(0, $this->auditCount('club.activate'));
        });
    }

    public function test_parent_approval_revalidates_its_student_binding_and_does_not_write_audit_on_denial(): void
    {
        $this->platform(function (): void {
            $id = $this->pending();
            $this->onOwner = function (string $call) use ($id): void {
                if ($call === 'children') {
                    $this->onOwner = null;
                    $this->independent()->prepare('UPDATE school.org_club_members SET student_id = ? WHERE id = ?')->execute([$this->accounts[3], $id]);
                }
            };
            $this->deny(fn () => app(ClubMembershipService::class)->recordParentApproval($id, $this->accounts[1]));
            self::assertNull(ClubMember::query()->findOrFail($id)->parent_approved_by);
            self::assertSame(0, $this->auditCount());
        });
    }

    public function test_request_revalidates_the_observed_club_school_before_creation(): void
    {
        $this->platform(function (): void {
            $this->onOwner = function (string $call): void {
                if ($call === 'children') {
                    $this->onOwner = null;
                    $this->independent()->prepare('UPDATE school.org_clubs SET school_id = ? WHERE id = ?')->execute([$this->facts->school()->id, $this->club->id]);
                }
            };
            $this->deny(fn () => $this->request(parent: true));
            self::assertSame(0, ClubMember::query()->count());
            self::assertSame(0, DB::table('carrier_outbox')->count());
        });
    }

    public function test_unrelated_actor_and_disabled_self_enrollment_do_not_create_memberships(): void
    {
        $this->platform(function (): void {
            $service = app(ClubMembershipService::class);
            $this->deny(fn () => $service->request($this->club->id, $this->accounts[0], $this->accounts[3]));
            $this->facts->settings['clubs.student_self_enroll'] = false;
            $this->deny(fn () => $this->request());
            self::assertSame(0, ClubMember::query()->count());
            $id = $this->request(parent: true);
            self::assertSame('pending', ClubMember::query()->findOrFail($id)->status->value);
        });
    }

    public function test_delayed_owner_leaves_member_club_and_permission_rows_available_to_an_independent_login(): void
    {
        $this->platform(function (): void {
            $id = $this->pending();
            $this->onOwner = function () use ($id): void {
                $this->onOwner = null;
                $pdo = $this->independent();
                $pdo->beginTransaction();
                foreach (['org_clubs' => $this->club->id, 'org_club_members' => $id, 'org_club_staff' => $this->staff->id, 'org_club_staff_verifications' => $this->verification->id] as $table => $row) {
                    $query = $pdo->prepare('SELECT id FROM school.'.$table.' WHERE id = ? FOR UPDATE NOWAIT');
                    $query->execute([$row]);
                    self::assertSame($row, $query->fetchColumn());
                }
                usleep(150_000);
                $pdo->commit();
            };
            app(ClubMembershipService::class)->activate($id, $this->accounts[2]);
            self::assertSame('active', ClubMember::query()->findOrFail($id)->status->value);
        });
    }

    public static function rollbackPaths(): array
    {
        return ['request' => ['request'], 'approval' => ['approval'], 'activation' => ['activation']];
    }

    #[DataProvider('rollbackPaths')]
    public function test_rollback_after_prepared_io_removes_status_fields_audit_and_outbox(string $path): void
    {
        $this->platform(function () use ($path): void {
            $id = $path === 'request' ? null : $this->pending();
            $audit = Mockery::mock(AuditPort::class);
            $realAudit = app(AuditPort::class);
            $audit->shouldReceive('write')->andReturnUsing(function ($record) use ($realAudit): never {
                $realAudit->write($record);
                throw new RuntimeException('injected audit failure');
            });
            app()->instance(AuditPort::class, $audit);
            app()->forgetInstance(StateMachinePort::class);
            try {
                $service = app(ClubMembershipService::class);
                match ($path) {
                    'request' => $this->request(parent: true),
                    'approval' => $service->recordParentApproval($id, $this->accounts[1]),
                    'activation' => $service->activate($id, $this->accounts[2]),
                };
                self::fail('Expected audit failure.');
            } catch (RuntimeException $error) {
                self::assertSame('injected audit failure', $error->getMessage());
            }
            if ($id === null) {
                self::assertSame(0, ClubMember::query()->count());
            } else {
                $member = ClubMember::query()->findOrFail($id);
                self::assertSame('pending', $member->status->value);
                self::assertNull($member->joined_at);
                self::assertNull($member->parent_approved_by);
                self::assertNull($member->parent_approved_at);
            }
            self::assertSame(0, DB::table('carrier_outbox')->count());
            self::assertSame(0, $this->auditCount());
            self::assertContains($path === 'activation' ? 'parents' : 'children', $this->calls);
        });
    }

    public function test_unprepared_standalone_predicates_refuse_ambient_io(): void
    {
        $this->platform(function (): void {
            $id = $this->pending();
            $subject = ClubMember::query()->findOrFail($id)->attributesToArray();
            $guard = app(ClubMembershipGuard::class);
            $policy = app(ClubMembershipPolicy::class);
            DB::transaction(function () use ($guard, $policy, $subject): void {
                $this->deny(fn () => $guard->activate($subject));
                $this->deny(fn () => $policy->request($this->accounts[1], ['club_id' => $this->club->id, 'student_id' => $this->accounts[0]]));
                $this->deny(fn () => $policy->leader($this->accounts[2], $subject));
                $this->deny(fn () => $policy->applicant($this->accounts[1], $subject));
            });
            self::assertSame([], $this->calls);
        });
    }

    public static function tampering(): array
    {
        return ['actor' => ['actor'], 'edge' => ['edge'], 'payload' => ['payload'], 'subject' => ['subject']];
    }

    #[DataProvider('tampering')]
    public function test_observation_is_bound_to_the_exact_actor_edge_payload_and_subject(string $tamper): void
    {
        $this->platform(function () use ($tamper): void {
            $id = $this->pending();
            $other = $this->pending($this->accounts[3]);
            $real = app(StateMachinePort::class);
            $proxy = Mockery::mock(StateMachinePort::class);
            $proxy->shouldReceive('fire')->once()->andReturnUsing(fn (string $edge, string $subjectType, string $subjectId, ?string $actorId, array $payload): string => $real->fire(
                $tamper === 'edge' ? 'club.remove' : $edge, $subjectType, $tamper === 'subject' ? $other : $subjectId,
                $tamper === 'actor' ? $this->accounts[3] : $actorId, $tamper === 'payload' ? ['parent_approved' => true, 'is_minor' => false] : $payload));
            app()->instance(StateMachinePort::class, $proxy);
            $this->deny(fn () => app(ClubMembershipService::class)->activate($id, $this->accounts[2]));
            self::assertSame('pending', ClubMember::query()->findOrFail($id)->status->value);
            self::assertSame('pending', ClubMember::query()->findOrFail($other)->status->value);
            self::assertSame(0, DB::table('carrier_outbox')->count());
        });
    }

    public function test_creation_observation_cannot_be_replaced_with_payload_authority_or_another_student(): void
    {
        $this->platform(function (): void {
            $real = app(StateMachinePort::class);
            $proxy = Mockery::mock(StateMachinePort::class);
            $proxy->shouldReceive('create')->once()->andReturnUsing(function (string $edge, string $subjectType, array $payload, ?string $actorId) use ($real): string {
                return $real->create($edge, $subjectType, [...$payload, 'student_id' => $this->accounts[3], 'parent_approved' => true, 'is_minor' => false], $actorId);
            });
            app()->instance(StateMachinePort::class, $proxy);
            $this->deny(fn () => $this->request(parent: true));
            self::assertSame(0, ClubMember::query()->count());
            self::assertSame(0, DB::table('carrier_outbox')->count());
        });
    }

    public function test_real_identity_http_current_parent_revocation_minor_unknown_and_adult_semantics(): void
    {
        $owners = new OwnerApplications;
        $secret = bin2hex(random_bytes(24));
        $url = $owners->serve('identity', [['caller' => 'school', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['identity.guardianship.read', 'identity.principal.resolve']]]);
        $before = ['SCHOOL_IDENTITY_URL' => getenv('SCHOOL_IDENTITY_URL'), 'SCHOOL_IDENTITY_CREDENTIAL' => getenv('SCHOOL_IDENTITY_CREDENTIAL')];
        putenv('SCHOOL_IDENTITY_URL='.$url);
        putenv('SCHOOL_IDENTITY_CREDENTIAL='.$secret);
        app()->forgetInstance(ParentRelationshipReader::class);
        app()->forgetInstance(StudentAgeReader::class);
        $facts = function (?string $parent, ?string $birthDate) use ($owners): void {
            $result = $owners->run('identity', 'modules/identity/Identity/tests/Fixtures/academy-membership-facts.php', ['student' => $this->accounts[0], 'parent' => $parent, 'birth_date' => $birthDate]);
            self::assertSame('identity_runtime', $result['login']);
            // Identity facts are memoized per request (scoped, D-22); a fact change starts a new request here.
            app()->forgetInstance(IdentityPrincipals::class);
        };
        try {
            $this->platform(function () use ($facts): void {

                $facts($this->accounts[1], '2015-01-01');
                $id = $this->request();
                $this->deny(fn () => app(ClubMembershipService::class)->recordParentApproval($id, $this->accounts[3]));
                $this->deny(fn () => app(ClubMembershipService::class)->activate($id, $this->accounts[2]));
                app(ClubMembershipService::class)->recordParentApproval($id, $this->accounts[1]);
                $facts(null, '2015-01-01');
                $this->deny(fn () => app(ClubMembershipService::class)->activate($id, $this->accounts[2]));
                $this->deny(fn () => app(ClubMembershipService::class)->withdraw($id, $this->accounts[1]));
                $facts(null, null);
                $this->deny(fn () => app(ClubMembershipService::class)->activate($id, $this->accounts[2]));
                $facts(null, '1990-01-01');
                app(ClubMembershipService::class)->activate($id, $this->accounts[2]);
                app(ClubMembershipService::class)->leave($id, $this->accounts[0]);
                $facts($this->accounts[1], '2015-01-01');
                $id = $this->request(parent: true);
                app(ClubMembershipService::class)->activate($id, $this->accounts[2]);
                self::assertSame('active', ClubMember::query()->findOrFail($id)->status->value);
                self::assertFalse(class_exists('Identity\\Domain\\Models\\User'));
            });
        } finally {
            $owners->stop();
            foreach ($before as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
        }
    }

    public static function races(): array
    {
        return ['capacity' => ['activate'], 'duplicate request' => ['request']];
    }

    #[DataProvider('races')]
    public function test_concurrent_observations_keep_capacity_and_open_memberships_unique(string $operation): void
    {
        $this->platform(function () use ($operation): void {
            $this->club->forceFill(['capacity' => 1])->save();
            $members = $operation === 'activate' ? [$this->pending(), $this->pending($this->accounts[3])] : [null, null];
            $barrier = storage_path('framework/testing/membership-'.bin2hex(random_bytes(8)));
            $processes = [];
            try {
                foreach ($members as $side => $member) {
                    $input = ['operation' => $operation, 'barrier' => $barrier, 'side' => $side, 'member' => $member,
                        'club' => $this->club->id, 'leader' => $this->accounts[2], 'student' => $this->accounts[0], 'parent' => $this->accounts[1]];
                    $worker = dirname(__DIR__, 2).'/Fixtures/membership-worker.php';
                    $process = new Process([PHP_BINARY, $worker, json_encode($input, JSON_THROW_ON_ERROR)], timeout: 25);
                    $process->start();
                    $processes[] = $process;
                }
                $deadline = microtime(true) + 10;
                while (! is_file($barrier.'.0') || ! is_file($barrier.'.1')) {
                    foreach ($processes as $process) {
                        self::assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
                    }
                    self::assertLessThan($deadline, microtime(true), 'Concurrent owner observations did not arrive.');
                    usleep(20_000);
                }
                touch($barrier.'.release');
                $results = [];
                foreach ($processes as $process) {
                    $process->wait();
                    self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
                    $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['result'];
                }
                sort($results);
                self::assertSame(['accepted', 'denied'], $results);
                self::assertSame(1, ClubMember::query()->where('status', $operation === 'activate' ? 'active' : 'pending')->count());
                self::assertSame(1, DB::table('carrier_outbox')->where('name', 'clubs.membership.changed')->count());
            } finally {
                foreach ($processes as $process) {
                    $process->stop();
                }
                foreach (glob($barrier.'.*') as $path) {
                    unlink($path);
                }
            }
        });
    }

    public function test_school_memberships_remain_tenant_bound_and_process_closure_has_no_owner_io(): void
    {
        $school = $this->facts->school()->id;
        $external = $this->platform(fn () => $this->pending());
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $this->club = Club::factory()->create(['school_id' => $school]);
            $staff = ClubStaff::factory()->create(['club_id' => $this->club->id, 'school_id' => $school, 'user_id' => $this->accounts[2]]);
            $verification = ClubStaffVerification::factory()->create(['school_id' => $school, 'club_staff_id' => $staff->id, 'status' => 'approved']);
            $staff->forceFill(['verification_id' => $verification->id])->save();
            $id = $this->request(parent: true);
            self::assertSame($school, ClubMember::query()->findOrFail($id)->school_id);
            app(ClubMembershipService::class)->activate($id, $this->accounts[2]);
            self::assertSame('active', ClubMember::query()->findOrFail($id)->status->value);
            $this->calls = [];
            DB::transaction(function (): void {
                self::assertSame(1, app(ClubMembershipService::class)->closeByProcess($this->accounts[0], $this->club->school_id, 'contingent.school_enrollment.closed'));
            });
            self::assertSame([], $this->calls);
            self::assertSame('left', ClubMember::query()->findOrFail($id)->status->value);
        });
        $this->platform(fn () => self::assertSame('pending', ClubMember::query()->findOrFail($external)->status->value));
    }

    private function observed(string $call): void
    {
        self::assertSame(0, DB::connection()->transactionLevel(), $call);
        $this->calls[] = $call;
        ($this->onOwner ?? static function (): void {})($call);
    }

    private function request(bool $parent = false): string
    {
        return app(ClubMembershipService::class)->request($this->club->id, $this->accounts[0], $this->accounts[$parent ? 1 : 0]);
    }

    private function pending(?string $student = null): string
    {
        return ClubMember::factory()->create(['club_id' => $this->club->id, 'school_id' => null, 'student_id' => $student ?? $this->accounts[0], 'created_by' => $this->accounts[1]])->id;
    }

    private function platform(Closure $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }

    private function deny(Closure $operation): void
    {
        try {
            $operation();
        } catch (LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('Expected membership denial.');
    }

    private function auditCount(?string $action = null): int
    {
        $query = $this->independent()->prepare('SELECT count(*) FROM school.carrier_audit'.($action === null ? '' : ' WHERE action = ?'));
        $query->execute($action === null ? [] : [$action]);

        return (int) $query->fetchColumn();
    }

    private function independent(): PDO
    {
        $config = DB::connection()->getConfig();
        $pdo = new PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'], $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('school_runtime', $pdo->query('SELECT session_user')->fetchColumn());

        return $pdo;
    }
}
