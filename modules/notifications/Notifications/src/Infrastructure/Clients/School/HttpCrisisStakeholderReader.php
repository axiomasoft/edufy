<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;
use Notifications\Application\Ports\School\CrisisStakeholderReader;

final readonly class HttpCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function recipientUserIds(string $studentId, array $roles): array
    {
        ServiceCatalog::requireCapability('notifications.crisis.inbox.recipients', 'notifications');
        $scope = $this->tenant->key();
        if ($scope->type !== 'school' || ! Str::isUuid($studentId)) {
            throw $this->unavailable('explicit_school_and_subject_required');
        }
        $result = $this->client->call('school.audience.resolve',
            ['school_id' => $scope->id, 'selector' => 'crisis_stakeholders', 'student_id' => $studentId, 'roles' => $roles], new CallContext(
                CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $scope->id,
                    'purpose' => 'audience.resolve'],
            ));
        $ids = $result->data['result']['actor_ids'] ?? null;
        if (! $result->ok() || $result->pending() || ($result->data['result']['complete'] ?? null) !== true || ! is_array($ids) || ! array_is_list($ids)
            || ! array_all($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
            throw $this->unavailable($result->error->value ?? 'contract_violation');
        }

        return $ids;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('notifications.school.crisis_stakeholder_reader.recipientUserIds', 'school', 'wire:'.$reason);
    }
}
