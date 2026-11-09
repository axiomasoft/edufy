<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\School;

use AiCore\Application\Ports\School\CrisisStakeholderReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Current School recipient facts; incomplete or unanswered audiences supply no authority. */
final readonly class HttpCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function recipientUserIds(string $studentId, array $roles): array
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw $this->unavailable('explicit_school_required');
        }
        $result = $this->client->call('school.audience.resolve', [
            'school_id' => $scope->id, 'selector' => 'crisis_stakeholders', 'student_id' => $studentId, 'roles' => $roles,
        ], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $scope->id, 'purpose' => 'school.audience.resolve'],
        ));
        $audience = $result->data['result'] ?? null;
        $ids = $audience['actor_ids'] ?? null;
        if (! $result->ok() || $result->pending() || ($audience['complete'] ?? null) !== true || ! is_array($ids) || ! array_is_list($ids)) {
            throw $this->unavailable($result->error->value ?? 'contract_violation');
        }

        return $ids;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.school.crisis_stakeholder_reader.recipientUserIds', 'school', 'wire:'.$reason);
    }
}
