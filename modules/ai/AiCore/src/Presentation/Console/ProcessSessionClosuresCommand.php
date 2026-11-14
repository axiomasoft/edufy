<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Interactive\ProcessSessionClosure;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class ProcessSessionClosuresCommand extends Command
{
    protected $signature = 'ai:sessions:process {schoolId}';

    protected $description = 'Admits/finalizes at most 100 durable session closures in one school; LLM execution uses ai:runs:work.';

    public function handle(ProcessSessionClosure $worker, TenantContext $tenant): int
    {
        $school = (string) $this->argument('schoolId');
        $outcomes = $tenant->runFor(new TenantKey('school', $school), function () use ($school, $worker): array {
            // School read scope also returns platform rows (school_id null). Claim only this school.
            $query = static fn () => AiSession::query()->where('ai_sessions.school_id', $school)->whereIn('closure_state', ['pending', 'queued']);
            $ids = $query()->whereNull('closure_retry_at')->orderBy('updated_at')->limit(100)->pluck('id');
            if ($ids->count() < 100) {
                $ids = $ids->concat($query()->where('closure_retry_at', '<=', now())
                    ->orderBy('closure_retry_at')->limit(100 - $ids->count())->pluck('id'));
            }
            $outcomes = [];
            foreach ($ids as $id) {
                $outcome = $worker->execute($school, (string) $id);
                $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
            }

            return $outcomes;
        });
        $this->info(json_encode($outcomes, JSON_THROW_ON_ERROR));

        return isset($outcomes['deferred']) || isset($outcomes['operator_needed']) ? self::FAILURE : self::SUCCESS;
    }
}
