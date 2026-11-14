<?php

declare(strict_types=1);

namespace Clubs\Presentation\Console;

use Clubs\Application\Ports\Platform\LifecycleSchoolDirectory;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubVettingProcess;
use Clubs\Domain\Models\ClubStaffVerification;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ExpireClubPrescreenHoldCommand extends Command
{
    protected $signature = 'clubs:expire-prescreen-holds {schoolId?} {--platform : Только внешкольные заявки}';

    protected $description = 'Переводит просроченный пре-скрин секции в ручную проверку без выдачи допуска.';

    public function handle(TenantContext|\Closure|null $tenant = null, SettingsPort|\Closure|null $settings = null, LifecycleSchoolDirectory|\Closure|null $schools = null, ClubVettingProcess|\Closure|null $process = null): int
    {
        SchoolAdmission::require('school.vetting.expire_holds');
        $tenant = SchoolAdmission::resolve($tenant, TenantContext::class);
        $settings = SchoolAdmission::resolve($settings, SettingsPort::class);
        $schools = SchoolAdmission::resolve($schools, LifecycleSchoolDirectory::class);
        $process = SchoolAdmission::resolve($process, ClubVettingProcess::class);
        $schoolId = $this->argument('schoolId');
        if ($schoolId !== null && $this->option('platform')) {
            return self::INVALID;
        }
        $expire = function (?string $school) use ($settings, $process): void {
            $scopeIds = $school === null ? [] : ['school' => $school];
            $minutes = $settings->resolve(key: 'ai.vetting_prescreen_hold_timeout_minutes', scopeIds: $scopeIds);
            if (! is_int($minutes) || $minutes < 0) {
                throw new LogicException('Не задан корректный таймаут hold.');
            }
            ClubStaffVerification::query()->where('school_id', $school)->where('status', 'prescreen_hold')
                ->where('updated_at', '<=', now()->subMinutes($minutes))->chunkById(100, function ($records) use ($process, $minutes, $school): void {
                    foreach ($records as $record) {
                        DB::transaction(function () use ($record, $process, $minutes, $school): void {
                            // School scope also matches platform rows; lock only the row still owned by this pass.
                            $current = ClubStaffVerification::query()->whereKey($record->id)->where('school_id', $school)->lockForUpdate()->first();
                            if ($current === null || $current->status->value !== 'prescreen_hold'
                                || $current->case_id !== $record->case_id || $current->request_id !== $record->request_id
                                || $current->updated_at->isAfter(now()->subMinutes($minutes))) {
                                return;
                            }
                            $process->fire(edge: 'club_vetting.prescreen_resolved_allow', verificationId: $current->id, payload: ['_incomplete' => true, 'case_id' => $current->case_id, 'request_id' => $current->request_id, 'review_notes' => 'Пре-скрин не завершён до истечения таймаута.'], actorId: null);
                        });
                    }
                });
        };
        try {
            if (is_string($schoolId)) {
                $tenant->runFor(new TenantKey('school', $schoolId), fn () => $expire($schoolId));
            } else {
                $tenant->runFor(TenantKey::platform(), fn () => $expire(null));
                if (! $this->option('platform')) {
                    foreach ($schools->schoolIds() as $id) {
                        $tenant->runFor(new TenantKey('school', $id), fn () => $expire($id));
                    }
                }
            }
        } finally {
            $tenant->clear();
        }

        return self::SUCCESS;
    }
}
