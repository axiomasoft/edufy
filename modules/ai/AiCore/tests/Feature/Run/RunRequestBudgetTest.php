<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Run\RunDataAdmission;
use AiCore\Application\Run\RunRequestObservations;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Deadline;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;

final class RunRequestBudgetTest extends ServiceTestCase
{
    use AiWireFixture, CommittedRunDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
    }

    public function test_reads_are_deduplicated_and_revocation_is_visible_to_next_request(): void
    {
        $student = (string) Str::uuid7();
        $code = 'content_script_writer';
        $world = InteractiveWorld::world();
        $world->consent($this->actor, $student, $this->school, 'personal_data');
        $consents = Mockery::mock(ConsentService::class);
        $consents->shouldReceive('current')->twice()->andReturnUsing($world->current(...));
        app()->instance(ConsentService::class, $consents);
        $erasures = Mockery::mock(ErasureReviewSource::class);
        $erasures->shouldReceive('requests')->with($student)->twice()->andReturn([]);
        app()->instance(ErasureReviewSource::class, $erasures);
        $grants = Mockery::mock(EntitlementPort::class);
        $grants->shouldReceive('isAgentEnabled')->once()->andReturn(true);
        app()->instance(EntitlementPort::class, $grants);
        $request = new AgentRunRequest(agentCode: $code, schoolId: $this->school, input: [],
            studentId: $student, initiatedBy: $this->actor, operationId: (string) Str::uuid7());
        $run = fn () => $this->scope(fn () => app(StartAgentRun::class)->run($request));
        $first = new RunRequestObservations;
        RunRequestObservations::runWith($first, function () use ($run): void {
            self::assertSame($run()->taskId, $run()->taskId);
        });
        self::assertSame(4, $first->downstreamCallCount());

        $world->consent($this->actor, $student, $this->school, 'personal_data', false);
        $this->expectException(ValidationException::class);
        RunRequestObservations::runWith(new RunRequestObservations, fn () => $this->scope(
            fn () => app(RunDataAdmission::class)->observe($this->school, $student, $code),
        ));
    }

    public function test_school_erasure_short_circuits_and_unwinds_context(): void
    {
        $student = (string) Str::uuid7();
        InteractiveWorld::world()->consent($this->actor, $student, $this->school, 'personal_data');
        $erasures = Mockery::mock(ErasureReviewSource::class);
        $erasures->shouldReceive('requests')->with($student)->once()->andReturn([['id' => 'pending']]);
        app()->instance(ErasureReviewSource::class, $erasures);
        try {
            RunRequestObservations::runWith(new RunRequestObservations, fn () => $this->scope(
                fn () => app(RunDataAdmission::class)->observe($this->school, $student, 'content_script_writer'),
            ));
            self::fail('School erasure must block admission.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('consent', $error->errors());
        }
        self::assertNull(RunRequestObservations::current());
    }

    public function test_low_budget_stops_paid_run_before_intent(): void
    {
        $reservations = Mockery::mock(CommerceReservations::class);
        $reservations->shouldNotReceive('reserve');
        app()->instance(CommerceReservations::class, $reservations);
        $request = new AgentRunRequest(agentCode: 'content_script_writer', schoolId: $this->school,
            input: [], estimate: '1.0000', initiatedBy: $this->actor);
        $this->scope(function () use ($request): void {
            try {
                RunRequestObservations::runWith(new RunRequestObservations(Deadline::fromRemainingMs(500)),
                    fn () => app(StartAgentRun::class)->run($request));
                self::fail('Expected a pre-reservation timeout.');
            } catch (WireException $error) {
                self::assertSame(0, AiTask::query()->count());
                self::assertSame(0, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count());
                self::assertSame(Outcome::NotApplied, $error->outcome);
                self::assertSame(ErrorCode::Unavailable, $error->error);
                self::assertSame([
                    ['reason' => 'wire.deadline_exceeded'],
                    ['reason' => 'commerce.reserve'],
                ], $error->details);
            }
        });
    }
}
