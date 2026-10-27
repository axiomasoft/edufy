<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Infrastructure\Clients\Identity\HttpActorPrincipal;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ActorPrincipalWireTest extends TestCase
{
    public function test_identity_proves_the_actor_for_the_ai_audience_without_forwarding_payload_ids(): void
    {
        $calls = 0;
        $principal = $this->principal(function ($request) use (&$calls): Response {
            $calls++;
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['audience' => 'ai', 'school_id' => '01920000-0000-7000-8000-0000000000a1', 'operation' => 'ai.runs.request'], $body['payload']);
            self::assertSame('opaque-credential', $body['actor_credential']);
            self::assertSame('platform', $body['scope']['type']);

            return new Response(200, [], json_encode(['operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => ['account_id' => '01920000-0000-7000-8000-0000000000b1', 'session_revision' => 1,
                    'principal_revision' => 1, 'expires_at' => '2026-10-28T00:00:00Z',
                    'school_id' => $body['payload']['school_id'], 'operation' => $body['payload']['operation']]]], JSON_THROW_ON_ERROR));
        });
        self::assertSame('01920000-0000-7000-8000-0000000000b1', $principal->accountId('opaque-credential', '01920000-0000-7000-8000-0000000000a1', 'ai.runs.request'));
        self::assertSame(1, $calls);
    }

    public function test_denial_unavailable_and_malformed_owner_responses_never_become_a_principal_or_retry(): void
    {
        foreach ([403, 503, 200] as $status) {
            $calls = 0;
            $principal = $this->principal(function ($request) use ($status, &$calls): Response {
                $calls++;
                $id = json_decode((string) $request->getBody(), true)['operation_id'];
                $body = $status === 200 ? ['operation_id' => $id, 'status' => 'done', 'revision' => null, 'data' => ['result' => 'forged-account']]
                    : ['code' => $status === 403 ? 'forbidden' : 'unavailable', 'operation_id' => $id, 'correlation_id' => null,
                        'retryable' => $status === 503, 'outcome' => 'not_applied', 'details' => []];

                return new Response($status, [], json_encode($body, JSON_THROW_ON_ERROR));
            });
            try {
                $principal->accountId('opaque-credential', '01920000-0000-7000-8000-0000000000a1', 'ai.runs.request');
                self::fail('An owner failure was accepted as a principal.');
            } catch (WireException $error) {
                self::assertSame($status === 403 ? ErrorCode::Forbidden : ErrorCode::Unavailable, $error->error);
            }
            self::assertSame(1, $calls);
        }
    }

    public function test_missing_credential_or_identity_configuration_refuses_without_io(): void
    {
        foreach ([null, 'opaque-credential'] as $credential) {
            try {
                (new HttpActorPrincipal(null))->accountId($credential, '01920000-0000-7000-8000-0000000000a1', 'ai.runs.request');
                self::fail('Missing principal authority was accepted.');
            } catch (WireException $error) {
                self::assertSame($credential === null ? ErrorCode::Unauthenticated : ErrorCode::Unavailable, $error->error);
            }
        }
    }

    public function test_all_additive_owner_contract_examples_validate(): void
    {
        $catalog = $this->catalog();
        foreach (['ai.runs.read', 'ai.runs.decide', 'ai.agents.read'] as $id) {
            $operation = $catalog->operation($id);
            foreach (['request' => $operation->requestSchemaId, 'response' => $operation->responseSchemaId] as $key => $schema) {
                self::assertSame([], $catalog->validator()->validate($operation->examples[$key], $schema), $id.' '.$key);
            }
        }
        $event = json_decode(file_get_contents($catalog->contractsDir.'/ai/events/aicore.run.completed/v1.schema.json'));
        foreach ($event->examples as $example) {
            self::assertSame([], $catalog->validator()->validate($example, $event->{'$id'}));
        }
    }

    public function test_identity_must_attest_the_exact_school_and_operation_including_legacy_responses(): void
    {
        $school = '01920000-0000-7000-8000-0000000000a1';
        foreach ([[], ['school_id' => $school, 'operation' => 'ai.runs.read'],
            ['school_id' => '01920000-0000-7000-8000-0000000000a2', 'operation' => 'ai.runs.request']] as $scope) {
            $principal = $this->principal(function ($request) use ($scope): Response {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return new Response(200, [], json_encode(['operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                    'data' => ['result' => ['account_id' => '01920000-0000-7000-8000-0000000000b1', 'session_revision' => 1,
                        'principal_revision' => 1, 'expires_at' => '2026-10-28T00:00:00Z', ...$scope]]], JSON_THROW_ON_ERROR));
            });
            try {
                $principal->accountId('opaque-credential', $school, 'ai.runs.request');
                self::fail('Unattested scope authenticated an actor.');
            } catch (WireException $error) {
                self::assertSame(ErrorCode::Forbidden, $error->error);
            }
        }
    }

    public function test_platform_scope_and_unknown_operations_cannot_use_a_school_credential(): void
    {
        $principal = $this->principal(function (): Response {
            self::fail('Invalid authorization context performed IO.');
        });
        foreach ([[null, 'ai.runs.read'], ['invalid', 'ai.runs.request'],
            ['01920000-0000-7000-8000-0000000000a1', '*']] as [$school, $operation]) {
            try {
                $principal->accountId('opaque-credential', $school, $operation);
                self::fail('Invalid context authenticated an actor.');
            } catch (WireException $error) {
                self::assertSame(ErrorCode::Forbidden, $error->error);
            }
        }
    }

    private function principal(callable $respond): HttpActorPrincipal
    {
        return new HttpActorPrincipal(new WireClient($this->catalog(), new OwnerEndpoint('ai', 'identity', 'http://identity.test', str_repeat('secret', 8), testing: true),
            http: new Client(['handler' => fn ($request) => Create::promiseFor($respond($request))])));
    }

    private function catalog(): ContractCatalog
    {
        return new ContractCatalog(dirname(__DIR__, 6).'/contracts');
    }
}
