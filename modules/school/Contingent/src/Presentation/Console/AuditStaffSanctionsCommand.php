<?php

declare(strict_types=1);

namespace Contingent\Presentation\Console;

use Contingent\Infrastructure\Moderation\StaffSanctionAudit;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/** Read-only local inspection; there is deliberately no apply mode. */
final class AuditStaffSanctionsCommand extends Command
{
    protected $signature = 'contingent:staff-sanction-audit
        {--school= : Exact school UUID}
        {--after= : Resume after this staff membership UUID}
        {--page-size=100 : Inactive memberships per invocation (1-500)}';

    protected $description = 'Inspect legacy staff sanction provenance in one read-only page; preserve all memberships.';

    public function handle(TenantContext $tenant, StaffSanctionAudit $audit): int
    {
        $school = $this->option('school');
        $after = $this->option('after');
        $size = $this->option('page-size');
        if (! is_string($school) || ! Str::isUuid($school)
            || ($this->input->hasParameterOption('--after') && (! is_string($after) || ! Str::isUuid($after)))
            || ! is_string($size) || preg_match('/^[1-9][0-9]{0,2}$/D', $size) !== 1 || (int) $size > 500) {
            $this->error('Provide --school=UUID, optional --after=UUID and --page-size from 1 to 500.');

            return self::INVALID;
        }

        try {
            $page = $tenant->runFor(new TenantKey('school', $school), fn (): array => $audit->page($school, $after, (int) $size));
            $this->line(json_encode($page, JSON_THROW_ON_ERROR));
            $this->line('Dry-run only: all memberships preserved. Owner facts do not establish legacy deactivation provenance.');
            $this->line('Resume observes live rows; page exhaustion is not source completeness or cutover readiness.');
            if ($page['next_after'] !== null) {
                $this->line('Resume: php artisan contingent:staff-sanction-audit --school='.$school.' --after='.$page['next_after'].' --page-size='.$size);
            }

            return self::SUCCESS;
        } catch (Throwable) {
            // Do not print SQL, credentials, restore tokens or opaque owner checkpoint tokens.
            $this->error('Staff sanction audit failed; no reconciliation was applied.');

            return self::FAILURE;
        }
    }
}
