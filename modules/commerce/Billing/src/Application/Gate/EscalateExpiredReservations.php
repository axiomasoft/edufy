<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Domain\LegacyMorphTypes;
use Billing\Contracts\SlotReservation;
use Billing\Domain\Events\ReservationExpired;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.gate.escalateexpiredreservations.execute');
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function (): int {
            $ttlMinutes = ModelSnapshot::intFromScalar(\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.reservation_ttl_minutes'));
            $escalated = 0;

            foreach (\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->slots, \Billing\Infrastructure\Gate\SlotReservationRepository::class)->expiredWithoutEscalation(ttlMinutes: $ttlMinutes) as $slot) {
                $schoolId = $this->schoolIdForSlot(slot: $slot);
                if ($schoolId === null) {
                    continue;
                }

                \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
                    schoolId: $schoolId,
                    operation: function () use ($slot): void {
                        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new ReservationExpired(
                            tenant: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
                            registry: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
                            payload: [
                                'task_id' => $slot->taskId,
                                'agent_code' => $slot->agentCode,
                                'credit_account_id' => $slot->creditAccountId,
                                'initiated_by' => $slot->initiatedBy,
                            ],
                        ));
                    },
                );

                \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->slots, \Billing\Infrastructure\Gate\SlotReservationRepository::class)->markEscalated(taskId: $slot->taskId);
                \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->metrics, \Billing\Infrastructure\Gate\GateMetrics::class)->recordExpiredReservation();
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

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.gate.escalateexpiredreservations.schoolIdForSlot');
        $schoolId = DB::table('bil_credit_accounts')
            ->where('id', $accountId)
            ->whereIn('holder_type', self::SCHOOL_HOLDER_TYPES)
            ->value('holder_id');

        return is_string($schoolId) ? $schoolId : null;
    }
}
