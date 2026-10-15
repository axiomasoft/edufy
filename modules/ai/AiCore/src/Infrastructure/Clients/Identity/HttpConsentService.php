<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentRequest;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Current consent is an owner read; a transport error never becomes an absent or granted decision. */
final readonly class HttpConsentService implements ConsentService
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        if ($scope !== ($schoolId === null ? ConsentScope::Platform : ConsentScope::School)) {
            throw new \InvalidArgumentException('Consent scope and school must agree.');
        }
        $value = $this->read('current', ['student_id' => $studentId, 'type' => $type, 'scope' => $scope->value, 'school_id' => $schoolId], $schoolId);

        return $this->record($value, $studentId, $type, $schoolId, 'current');
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        $school = $this->tenant->key()->storedId();
        $value = $this->read('current_scoped', ['student_id' => $studentId, 'type' => $type, 'scope_type' => $scopeType, 'scope_id' => $scopeId], $school);

        return $this->record($value, $studentId, $type, $school, 'current_scoped');
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        $value = $this->read('is_granted', ['student_id' => $studentId, 'type' => $type, 'school_id' => $schoolId], $schoolId);
        if (! is_bool($value)) {
            throw $this->unavailable('is_granted', 'contract_violation');
        }

        return $value;
    }

    // AI read wiring does not confer authority to mutate Identity consent. These remain explicit open B2 work.
    public function grant(ConsentRequest $request): ConsentRecord
    {
        return (new IdentityConsentService)->grant($request);
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        return (new IdentityConsentService)->revoke($request);
    }

    private function read(string $operation, array $payload, ?string $school): mixed
    {
        $result = $this->client->call('identity.consent_service.'.$operation, $payload, new CallContext(
            CallContext::uuid(), CallContext::uuid(),
            ['type' => $school === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $school, 'purpose' => 'consent_service.'.$operation],
        ));
        if (! $result->ok() || $result->pending() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($operation, $result->error?->value ?? 'contract_violation');
        }

        return $result->data['result'];
    }

    private function record(mixed $value, string $student, string $type, ?string $school, string $operation): ?ConsentRecord
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || ($value['student_id'] ?? null) !== $student || ($value['type'] ?? null) !== $type
            || ! array_key_exists('school_id', $value) || $value['school_id'] !== $school
            || ! is_bool($value['granted'] ?? null)) {
            throw $this->unavailable($operation, 'consent_reference_mismatch');
        }

        return new ConsentRecord($value['id'], $value['actor_id'], $student, $type, $school,
            $value['policy_version'], $value['granted'], $value['granted_at']);
    }

    private function unavailable(string $operation, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.identity.consent_service.'.$operation, 'identity', 'wire:'.$reason);
    }
}
