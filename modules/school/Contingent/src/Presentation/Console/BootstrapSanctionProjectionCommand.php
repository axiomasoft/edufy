<?php

declare(strict_types=1);

namespace Contingent\Presentation\Console;

use Contingent\Domain\Models\SanctionProjectionRun;
use Contingent\Infrastructure\Moderation\SanctionProjectionBootstrap;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Operator-only preparation. Registration does not schedule work or activate the projection. */
final class BootstrapSanctionProjectionCommand extends Command
{
    protected $signature = 'contingent:sanction-projection
        {--school= : Exact school UUID; covers teaching suspensions for this school only}
        {--platform : Covers platform bans only, without enumerating schools}
        {--restart : Explicitly discard this scope\'s checkpoint and start a new snapshot}
        {--page-size=100 : Records per owner page (1-500)}
        {--max-pages=1 : Maximum owner pages in this invocation (1-100)}';

    protected $description = 'Prepare a scoped sanction snapshot/replay; resume by invoking again without --restart.';

    public function handle(TenantContext $tenant): int
    {
        $school = $this->option('school');
        $platform = $this->option('platform');
        $schoolRequested = $this->input->hasParameterOption('--school');
        if ($platform === $schoolRequested || ($schoolRequested && (! is_string($school) || ! Str::isUuid($school)))) {
            $this->error('Choose exactly one scope: --school=UUID or --platform.');

            return self::INVALID;
        }
        $pageSize = $this->boundedInteger($this->option('page-size'), 500);
        $maxPages = $this->boundedInteger($this->option('max-pages'), 100);
        if ($pageSize === null || $maxPages === null) {
            $this->error('--page-size must be an integer from 1 to 500; --max-pages must be an integer from 1 to 100.');

            return self::INVALID;
        }

        $key = $school === null ? TenantKey::platform() : new TenantKey('school', $school);
        $scopeOption = $school === null ? '--platform' : '--school='.$school;
        $resume = 'php artisan contingent:sanction-projection '.$scopeOption.' --page-size='.$pageSize.' --max-pages='.$maxPages;
        $pages = 0;
        try {
            // A nested transaction would keep its outer SQL locks across the owner's network call.
            if (DB::transactionLevel() !== 0) {
                $this->error('Run sanction projection outside any SQL transaction. No owner request was made.');

                return self::FAILURE;
            }

            return $tenant->runFor($key, function () use ($school, $pageSize, $maxPages, $resume, &$pages): int {
                // Resolve the authenticated owner adapter inside the error boundary: configuration can fail too.
                $bootstrap = $this->laravel->make(SanctionProjectionBootstrap::class);
                if ($this->option('restart')) {
                    $bootstrap->restart($school);
                }
                do {
                    $phase = $bootstrap->advance($school, $pageSize);
                    $pages++;
                } while ($phase !== 'complete' && $pages < $maxPages);

                $this->status($school, $pages);
                $this->line($school === null
                    ? 'Platform bans only; school teaching suspensions require separate --school=UUID passes.'
                    : 'This school only; platform bans require a separate --platform pass.');
                $this->line(($phase === 'complete' ? 'Poll again' : 'Resume').': '.$resume);

                return self::SUCCESS;
            });
        } catch (Throwable) {
            // Never render exception messages, owner responses, credentials or opaque continuation/cursor tokens.
            try {
                $tenant->runFor($key, fn () => $this->status($school, $pages));
            } catch (Throwable) {
                $this->line('phase=unknown coverage=unverified');
            }
            $this->error('Sanction projection failed; coverage is unverified. Check the Moderation endpoint, credential and export scope/epoch. Missing, invalid or expired checkpoints require --restart.');
            $this->line('Restart explicitly: '.$resume.' --restart');

            return self::FAILURE;
        }
    }

    private function boundedInteger(mixed $value, int $maximum): ?int
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,2}$/D', $value) === 1 && (int) $value <= $maximum
            ? (int) $value : null;
    }

    private function status(?string $school, int $pages): void
    {
        $run = SanctionProjectionRun::query()->find($school ?? 'platform');
        $this->line('scope='.($school === null ? 'platform' : 'school:'.$school)
            .' phase='.($run?->phase ?? 'missing').' pages_this_invocation='.$pages.' total_pages='.($run?->pages ?? 0)
            .' position='.($run?->position ?? 'unknown').' target_watermark='.($run?->target_watermark ?? 'unknown'));
    }
}
