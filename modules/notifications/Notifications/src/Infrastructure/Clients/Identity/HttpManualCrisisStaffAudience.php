<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Identity;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Notifications\Application\Ports\Identity\ManualCrisisStaffAudience;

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
        $result = $this->client->call('identity.school_membership_reader.admin_director_staff_user_ids', [],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'identity', 'id' => $schoolId,
                'purpose' => 'school_membership_reader.admin_director_staff_user_ids']));
        $ids = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($ids) || ! array_is_list($ids)
            || count($ids) > 1000 || ! array_all($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))) {
            throw new CapabilityUnavailable('notifications.identity.school_membership_reader.adminDirectorStaffUserIds', 'identity', 'wire:unavailable_staff_audience');
        }

        return array_values(array_unique(array_map(strtolower(...), $ids)));
    }
}
