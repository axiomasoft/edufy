<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Testing\TestResponse;
use Mockery;
use Psr\Http\Message\RequestInterface;
use SchoolOrg\Contracts\SchoolMembershipData;
use SchoolOrg\Contracts\SchoolMembershipReader;
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;
use SchoolOrg\Domain\Enums\SchoolEventKind;
use SchoolOrg\Domain\Enums\SchoolEventStatus;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\CanonicalAccount;

final class SchoolAssistedProcessHandlersTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $school;

    private string $actor;

    private string $bearer;

    private ContractCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $school = School::factory()->create(['type_id' => SchoolType::factory()->create()->id, 'network_id' => SchoolNetwork::factory()->create()->id]);
        $this->school = (string) $school->id;
        $this->actor = (string) CanonicalAccount::factory()->create()->id;
        $this->bearer = str_repeat('school-owner-test-', 4);
        $this->catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        config(['school.wire.credentials' => [[
            'caller' => 'student', 'testing' => true, 'sha256' => hash('sha256', $this->bearer),
            'operations' => ['school.assisted_processes.read', 'school.assisted_processes.act', 'school.assisted_processes.action_status'],
        ]]]);

        $memberships = Mockery::mock(SchoolMembershipReader::class);
        $memberships->shouldReceive('inSchool')->with($this->actor, $this->school)->andReturn(new SchoolMembershipData(true, false, [], []));
        $this->app->instance(SchoolMembershipReader::class, $memberships);

        $this->app->instance(PrincipalClient::class, new PrincipalClient(new WireClient(
            $this->catalog, new OwnerEndpoint('school', 'identity', 'https://identity.test', str_repeat('secret', 8), testing: true),
            http: new Client(['handler' => function (RequestInterface $request) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(['audience' => 'school'], $body['payload']);

                return Create::promiseFor(new Response(200, [], json_encode([
                    'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                    'data' => ['result' => ['account_id' => $this->actor, 'session_revision' => 1,
                        'principal_revision' => 1, 'expires_at' => now()->addHour()->toAtomString()]],
                ], JSON_THROW_ON_ERROR)));
            }]),
        )));
    }

    public function test_owner_reads_applies_replays_and_reconciles_exact_school_action(): void
    {
        [$event, $participant] = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): array {
            $event = SchoolEvent::factory()->create([
                'school_id' => $this->school, 'organizer_id' => $this->actor, 'event_kind' => SchoolEventKind::Assembly,
                'status' => SchoolEventStatus::Planned,
            ]);

            return [$event, SchoolEventParticipant::factory()->create([
                'event_id' => $event->id, 'user_id' => $this->actor, 'participant_role' => EventParticipantRole::Student,
                'status' => EventParticipantStatus::Invited,
            ])];
        });

        $selector = ['process_id' => $event->id, 'school_id' => $this->school, 'process_kind' => 'assembly', 'audience' => 'student'];
        $view = $this->wire('read', $selector)->assertOk()->assertJsonPath('data.result.confirmable', true)
            ->assertJsonPath('data.result.data_minimized', true)->json('data.result');
        $op = CallContext::uuid();
        $payload = $selector + [
            'fact_revision' => $view['fact_revision'], 'action_id' => $view['proposal']['action_id'],
            'proposal_digest' => $view['proposal']['proposal_digest'], 'action_payload' => $view['proposal']['action_payload'],
            'body_digest' => hash('sha256', 'confirmed'),
        ];
        $this->wire('act', [...$payload, 'school_id' => CallContext::uuid()])->assertForbidden();
        $this->wire('act', $payload, $op)->assertOk()->assertJsonPath('data.result.official_grade_inferred', false)
            ->assertJsonPath('data.result.owner_effect_ref', 'school-event-participant:'.$participant->id);
        $this->wire('act', $payload, $op)->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true');
        $this->wire('act', $payload)->assertConflict();
        $this->wire('action_status', ['process_id' => $event->id, 'target_operation_id' => $op])->assertOk()
            ->assertJsonPath('data.result.replayed', true);
        $this->wire('action_status', ['process_id' => CallContext::uuid(), 'target_operation_id' => $op])->assertNotFound();
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function () use ($participant): void {
            self::assertSame(EventParticipantStatus::Confirmed, $participant->refresh()->status);
        });
    }

    private function wire(string $action, array $payload, ?string $operationId = null): TestResponse
    {
        $operation = $this->catalog->operation('school.assisted_processes.'.$action);
        $context = new CallContext($operationId ?? CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'school', 'id' => $this->school, 'purpose' => 'assisted_processes.'.$action,
        ], actorCredential: 'school-principal');

        return $this->postJson($operation->path, $context->envelope($payload, $operation->isCommand()), [
            'Authorization' => 'Bearer '.$this->bearer,
        ]);
    }
}
