<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\CrisisStakeholderReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Current School recipient facts through the existing Identity facade; no local reconstruction. */
final readonly class HttpCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function recipientUserIds(string $studentId, array $roles): array
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw $this->unavailable('explicit_school_required');
        }
        $result = $this->client->call('identity.crisis_stakeholder_reader.recipient_user_ids', ['student_id' => $studentId, 'roles' => $roles], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'identity', 'id' => $scope->id, 'purpose' => 'crisis_stakeholder_reader.recipient_user_ids'],
        ));
        $ids = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($ids) || ! array_is_list($ids)) {
            throw $this->unavailable($result->error->value ?? 'contract_violation');
        }

        return $ids;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.identity.crisis_stakeholder_reader.recipientUserIds', 'identity', 'wire:'.$reason);
    }
}
