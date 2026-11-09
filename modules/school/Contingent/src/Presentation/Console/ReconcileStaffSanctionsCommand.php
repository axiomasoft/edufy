<?php

declare(strict_types=1);

namespace Contingent\Presentation\Console;

use Contingent\Infrastructure\Messaging\SanctionEventsSubscription;
use Contingent\Infrastructure\Moderation\StaffSanctionReconciliation;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

final class ReconcileStaffSanctionsCommand extends Command
{
    protected $signature = 'contingent:staff-sanction-reconcile
        {--school= : Exact school UUID}
        {--platform : Platform bans only}
        {--page-size=100 : Maximum owner records to apply (1-500)}';

    protected $description = 'Apply one verified sanction page; preserve memberships without restore provenance.';

    public function handle(TenantContext $tenant): int
    {
        $school = $this->option('school');
        $schoolRequested = $this->input->hasParameterOption('--school');
        $size = $this->option('page-size');
        if ($this->option('platform') === $schoolRequested
            || ($schoolRequested && (! is_string($school) || ! Str::isUuid($school)))
            || ! is_string($size) || preg_match('/^[1-9][0-9]{0,2}$/D', $size) !== 1 || (int) $size > 500) {
            $this->error('Choose --school=UUID or --platform and a --page-size from 1 to 500.');

            return self::INVALID;
        }
        try {
            SanctionEventsSubscription::assertAvailable();
            $result = $tenant->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school),
                fn (): array => $this->laravel->make(StaffSanctionReconciliation::class)->advance($school, (int) $size));
            $this->line('processed='.$result['processed'].' complete='.($result['complete'] ? 'true' : 'false'));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Reconciliation failed; enable admitted sanction delivery and verify current platform/school coverage. Resume after repairing coverage.');

            return self::FAILURE;
        }
    }
}
