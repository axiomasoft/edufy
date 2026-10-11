<?php

declare(strict_types=1);

namespace Contingent\Presentation\Console;

use Contingent\Application\Ports\Platform\SettingsPort;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class ExpirePrescreenHoldCommand extends Command
{
    protected $signature = 'contingent:expire-prescreen-holds {schoolId : UUID школы}';

    protected $description = 'Переводит просроченные hold пре-скрина в ручную проверку.';

    public function handle(SettingsPort $settings, StateMachinePort $machines, TenantContext $tenant): int
    {
        $schoolId = (string) $this->argument('schoolId');
        if ($schoolId === '') {
            return self::INVALID;
        }

        $tenant->runFor(new TenantKey('school', $schoolId), function () use ($settings, $machines): void {
            StaffVerification::query()->where('status', 'prescreen_hold')->orderBy('updated_at')->each(function (StaffVerification $verification) use ($settings, $machines): void {
                $minutes = $settings->resolve(key: 'ai.vetting_prescreen_hold_timeout_minutes', scopeIds: ['school' => $verification->school_id]);
                if (! is_int($minutes) || $verification->updated_at->addMinutes($minutes)->isFuture()) {
                    return;
                }

                $machines->fire(edge: 'vetting.prescreen_resolved_allow', subjectType: 'vetting', subjectId: $verification->id, actorId: null, payload: ['verdict' => 'allow', 'case_id' => $verification->case_id, 'review_notes' => 'Пре-скрин не завершён до истечения таймаута.']);
            });
        });

        return self::SUCCESS;
    }
}
