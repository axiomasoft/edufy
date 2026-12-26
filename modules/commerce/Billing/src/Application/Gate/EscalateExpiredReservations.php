<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Contracts\SlotReservation;
use Billing\Domain\Events\ReservationExpired;
use Billing\Domain\LegacyMorphTypes;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class EscalateExpiredReservations
{
    /** @var list<string> */
    private const SCHOOL_HOLDER_TYPES = ['org_schools', LegacyMorphTypes::SCHOOL];

    public function __construct(
        private SlotReservationRepository|false|null $slots = null,
        private SettingsPort|false|null $settings = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
        private GateMetrics|false|null $metrics = null,
    ) {}

    public function execute(): int
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.gate.escalateexpiredreservations.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function (): int {
            $ttlMinutes = ModelSnapshot::intFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'billing.reservation_ttl_minutes'));
            $escalated = 0;

            foreach (RuntimeOwnerAdmission::resolveCollaborator($this->slots, SlotReservationRepository::class)->expiredWithoutEscalation(ttlMinutes: $ttlMinutes) as $slot) {
                $schoolId = $this->schoolIdForSlot(slot: $slot);
                if ($schoolId === null) {
                    continue;
                }

                RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($slot): void {
                    RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new ReservationExpired(
                        tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
                        registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
                        payload: [
                            'task_id' => $slot->taskId,
                            'agent_code' => $slot->agentCode,
                            'credit_account_id' => $slot->creditAccountId,
                            'initiated_by' => $slot->initiatedBy,
                        ],
                    ));
                });

                RuntimeOwnerAdmission::resolveCollaborator($this->slots, SlotReservationRepository::class)->markEscalated(taskId: $slot->taskId);
                RuntimeOwnerAdmission::resolveCollaborator($this->metrics, GateMetrics::class)->recordExpiredReservation();
                $escalated++;
            }

            return $escalated;
        });
    }

    private function schoolIdForSlot(SlotReservation $slot): ?string
    {
        $accountId = $slot->creditAccountId;
        if ($accountId === null) {
            return null;
        }

        RuntimeOwnerAdmission::requireFor('commerce.application.gate.escalateexpiredreservations.schoolIdForSlot', 'commerce');
        $schoolId = DB::table('bil_credit_accounts')
            ->where('id', $accountId)
            ->whereIn('holder_type', self::SCHOOL_HOLDER_TYPES)
            ->value('holder_id');

        return is_string($schoolId) ? $schoolId : null;
    }
}
