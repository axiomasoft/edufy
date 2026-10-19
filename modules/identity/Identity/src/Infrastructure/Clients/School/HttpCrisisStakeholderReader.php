<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Identity\Application\Ports\School\CrisisStakeholderReader;

final readonly class HttpCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function recipientUserIds(string $studentId, array $roles): array
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw $this->unavailable('explicit_school_required');
        }
        $result = $this->client->call('school.crisis_stakeholder_reader.recipient_user_ids', ['student_id' => $studentId, 'roles' => $roles], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $scope->id, 'purpose' => 'crisis_stakeholder_reader.recipient_user_ids'],
        ));
        $ids = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($ids) || ! array_is_list($ids)) {
            throw $this->unavailable($result->error->value ?? 'contract_violation');
        }

        return $ids;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('identity.school.crisis_stakeholder_reader.recipientUserIds', 'school', 'wire:'.$reason);
    }
}
