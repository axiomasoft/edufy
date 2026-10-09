<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Platform\DataLifecycleRegistry;
use Journal\Domain\Models\Mark;

/** Journal marks retain at least five calendar years; archival snapshots are independent. */
final readonly class JournalRowRetention implements RetentionPolicy
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    public function model(): string
    {
        return Mark::class;
    }

    public function mechanism(): string
    {
        return 'journal-rows';
    }

    public function settingKey(): string
    {
        return '';
    }

    public function guards(): array
    {
        return ['5 calendar years', 'source references retain their marks'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $result = new RetentionResult;
        $this->registry->forEachContext(function () use ($at, $result): void {
            foreach (Mark::query()->where('created_at', '<', $at->subYears(5))->orderByDesc('created_at')->get() as $mark) {
                $result->candidates++;
                try {
                    DB::transaction(function () use ($mark, $result, $at): void {
                        $result->purged += Mark::query()->whereKey($mark->id)->purgeRetained(at: $at);
                    });
                } catch (QueryException $exception) {
                    if ($exception->getCode() !== '23503') {
                        throw $exception;
                    }
                    $result->skip('referenced');
                }
            }
        });

        return $result;
    }
}
