<?php

declare(strict_types=1);

namespace Contingent\Presentation\Console;

use Contingent\Application\Ports\Platform\SettingsPort;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class ExpirePrescreenHoldCommand extends Command
{
    protected $signature = 'contingent:expire-prescreen-holds {schoolId : UUID школы}';

    protected $description = 'Переводит просроченные hold пре-скрина в ручную проверку.';

    public function handle(SettingsPort $settings, StateMachinePort $machines, TenantContext $tenant): int
    {
        $schoolId = (string) $this->argument('schoolId');
        if (! Str::isUuid($schoolId)) {
            return self::INVALID;
        }

        $tenant->runFor(new TenantKey('school', $schoolId), function () use ($settings, $machines, $schoolId): void {
            // Keyset pages remain stable when transitions remove holds from this selection.
            $minutes = null;
            StaffVerification::query()->where('school_id', $schoolId)->where('status', 'prescreen_hold')->eachById(function (StaffVerification $verification) use ($settings, $machines, &$minutes): void {
                if ($minutes === null) {
                    $resolved = $settings->resolve(key: 'ai.vetting_prescreen_hold_timeout_minutes', scopeIds: ['school' => $verification->school_id]);
                    $minutes = is_int($resolved) ? $resolved : false;
                }
                if (! is_int($minutes) || $verification->updated_at->addMinutes($minutes)->isFuture()) {
                    return;
                }

                $machines->fire(edge: 'vetting.prescreen_resolved_allow', subjectType: 'vetting', subjectId: $verification->id, actorId: null, payload: ['verdict' => 'allow', 'case_id' => $verification->case_id, 'review_notes' => 'Пре-скрин не завершён до истечения таймаута.']);
            }, 100);
        });

        return self::SUCCESS;
    }
}
