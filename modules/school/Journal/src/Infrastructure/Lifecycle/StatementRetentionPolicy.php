<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Contingent\Contracts\StudentEducationLifecycle;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Application\Ports\Platform\DataLifecycleRegistry;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;

/** Personal-file statements: 50 years after education ends, independently of source journal rows. */
final readonly class StatementRetentionPolicy implements RetentionPolicy
{
    public function __construct(private StudentEducationLifecycle $education, private DataLifecycleRegistry $registry, private ArchiveAttachments $attachments) {}

    public function model(): string
    {
        return FinalizedStatement::class;
    }

    public function mechanism(): string
    {
        return 'academic-archive';
    }

    public function settingKey(): string
    {
        return '';
    }

    public function guards(): array
    {
        return ['personal_file: 50 calendar years after education; unknown completion retains archive', 'revision lineage', 'Files archive hold'];
    }

    public function retainUntil(FinalizedStatement $statement): ?CarbonImmutable
    {
        $latest = $statement->retain_until;
        foreach (FinalizedStatementEntry::query()->where('statement_id', $statement->id)->get() as $entry) {
            $completed = $this->education->completedOn(studentId: $entry->student_id);
            if ($completed === null) {
                return null;
            }
            $until = CarbonImmutable::parse($completed)->addYears(50)->endOfDay();
            $latest = $latest === null ? $until : $latest->max($until);
        }

        return $latest;
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $result = new RetentionResult;
        $this->registry->forEachContext(function () use ($at, $result): void {
            foreach (FinalizedStatement::query()->orderByDesc('finalized_at')->orderByDesc('id')->get() as $candidate) {
                DB::transaction(function () use ($candidate, $at, $result): void {
                    $statement = FinalizedStatement::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                    $result->candidates++;
                    $until = $this->retainUntil(statement: $statement);
                    if ($until === null || $until->greaterThanOrEqualTo($at) || FinalizedStatement::query()->where('revises_statement_id', $statement->id)->exists()) {
                        $result->skip('academic_archive');

                        return;
                    }
                    if (! $this->attachments->releaseExpired(attachableType: FinalizedStatement::class, attachableId: $statement->id)) {
                        $result->skip('legal_hold');

                        return;
                    }
                    DB::select("SELECT set_config('edufy.statement_purge_id', ?, true)", [$statement->id]);
                    FinalizedStatementEntry::query()->where('statement_id', $statement->id)->delete();
                    FinalizedStatement::query()->whereKey($statement->id)->delete();
                    DB::select("SELECT set_config('edufy.statement_purge_id', '', true)");
                    $result->purged++;
                });
            }
        });

        return $result;
    }
}
