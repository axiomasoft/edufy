<?php

declare(strict_types=1);

namespace Clubs\Presentation\Console;

use Clubs\Application\Materialization\MaterializeClubSessionsJob;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class MaterializeClubSessionsCommand extends Command
{
    protected $signature = 'clubs:materialize-sessions {clubId} {--from=} {--to=}';

    protected $description = 'Materialize planned club sessions within the configured horizon.';

    public function handle(MaterializeClubSessionsJob|\Closure|null $materializer = null, TenantContext|\Closure|null $tenant = null): int
    {
        AcademyAdmission::require('academy.sessions.materialize');
        $materializer = AcademyAdmission::resolve($materializer, MaterializeClubSessionsJob::class);
        $tenant = AcademyAdmission::resolve($tenant, TenantContext::class);
        $clubId = (string) $this->argument('clubId');
        if ($clubId === '' || ! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст и UUID секции.');

            return self::FAILURE;
        }
        $schoolId = DB::table('org_clubs')->where('id', $clubId)->value('school_id');
        $operation = fn (): array => $materializer->materialize(clubId: $clubId, from: $this->option('from'), to: $this->option('to'));
        $result = is_string($schoolId) ? $tenant->runFor(new TenantKey('school', $schoolId), $operation) : $tenant->runFor(TenantKey::platform(), operation: $operation);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
