<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Shared caller credential and envelope for the PLAN2.P4.3 identity producer wire tests. */
trait WireTestEnvelope
{
    private string $secret = 'identity-p43-boundary-secret-value-32';

    /** @param list<string> $operations */
    private function allowCaller(string $caller, array $operations): void
    {
        config()->set('identity.wire.credentials', [[
            'caller' => $caller, 'sha256' => hash('sha256', $this->secret), 'operations' => $operations, 'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{type: string, id: ?string}|null  $scope
     */
    private function wire(string $operation, array $payload, ?array $scope = null, ?string $operationId = null, ?string $actorCredential = null): TestResponse
    {
        $path = '/internal/v1/'.str_replace(['identity.', '.', '_'], ['', '/', '-'], $operation);
        $scope ??= ['type' => 'platform', 'id' => null];

        return $this->withToken($this->secret)->postJson($path, [
            'operation_id' => $operationId ?? (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => $actorCredential,
            'scope' => ['type' => $scope['type'], 'owner' => 'identity', 'id' => $scope['id'], 'purpose' => substr($operation, strlen('identity.'))],
            'reason' => null,
            'payload' => $payload,
        ] + (str_contains($operation, 'consent.grant') || str_contains($operation, 'consent.revoke') ? ['expected_revision' => null] : []));
    }
}
