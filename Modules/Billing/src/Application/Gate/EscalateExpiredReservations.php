<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use AiCore\Domain\Models\AiTaskSlot;
use Billing\Domain\Events\ReservationExpired;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class EscalateExpiredReservations
{
    /** @var list<string> */
    private const SCHOOL_HOLDER_TYPES = ['org_schools', 'SchoolOrg\\Domain\\Models\\School'];

    public function __construct(
        private SlotReservationRepository $slots,
        private SettingsPort $settings,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private GateMetrics $metrics,
    ) {}

    public function execute(): int
    {
        return $this->tenant->runPlatform(function (): int {
            $ttlMinutes = ModelSnapshot::intFromScalar($this->settings->resolve(key: 'billing.reservation_ttl_minutes'));
            $escalated = 0;

            foreach ($this->slots->expiredWithoutEscalation(ttlMinutes: $ttlMinutes) as $slot) {
                $schoolId = $this->schoolIdForSlot(slot: $slot);
                if ($schoolId === null) {
                    continue;
                }

                $this->tenant->runForSchool(
                    schoolId: $schoolId,
                    operation: function () use ($slot): void {
                        $this->events->publish(new ReservationExpired(
                            tenant: $this->tenant,
                            registry: $this->registry,
                            payload: [
                                'task_id' => $slot->task_id,
                                'agent_code' => $slot->agent_code,
                                'credit_account_id' => $slot->credit_account_id,
                                'initiated_by' => $slot->initiated_by,
                            ],
                        ));
                    },
                );

                $this->slots->markEscalated(taskId: $slot->task_id);
                $this->metrics->recordExpiredReservation();
                $escalated++;
            }

            return $escalated;
        });
    }

    private function schoolIdForSlot(AiTaskSlot $slot): ?string
    {
        $accountId = $slot->credit_account_id;
        if ($accountId === null) {
            return null;
        }

        $schoolId = DB::table('bil_credit_accounts')
            ->where('id', $accountId)
            ->whereIn('holder_type', self::SCHOOL_HOLDER_TYPES)
            ->value('holder_id');

        return is_string($schoolId) ? $schoolId : null;
    }
}
