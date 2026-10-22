<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Ports\School\ManualCrisisStaffAudience;

final readonly class HttpManualCrisisStaffAudience implements ManualCrisisStaffAudience
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function currentAdminIds(string $schoolId): array
    {
        ServiceCatalog::requireCapability('notifications.moderation_crisis.inbox.recipients', 'notifications');
        DB::transactionLevel() === 0 || throw new LogicException('Staff audience reads require committed intent data.');
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($this->tenant->key()->type !== 'school' || ! Str::isUuid($schoolId)) {
            throw new LogicException('Manual crisis audience requires an explicit school.');
        }
        $result = $this->client->call('school.audience.resolve', ['school_id' => $schoolId, 'selector' => 'school_admins'],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $schoolId,
                'purpose' => 'audience.resolve']));
        $ids = $result->data['result']['actor_ids'] ?? null;
        if (! $result->ok() || $result->pending() || ($result->data['result']['complete'] ?? null) !== true || ! is_array($ids) || ! array_is_list($ids)
            || count($ids) > 1000 || ! array_all($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
            throw new CapabilityUnavailable('notifications.school.school_membership_reader.adminDirectorStaffUserIds', 'school', 'wire:unavailable_staff_audience');
        }

        return array_values(array_unique(array_map(strtolower(...), $ids)));
    }
}
