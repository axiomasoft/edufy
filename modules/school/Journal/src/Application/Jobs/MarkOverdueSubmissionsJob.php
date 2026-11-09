<?php

declare(strict_types=1);

namespace Journal\Application\Jobs;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;

final class MarkOverdueSubmissionsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    /** @param list<string>|null $submissionIds */
    public function __construct(public string $schoolId, public ?array $submissionIds = null) {}

    public function handle(StateMachinePort $machine, TenantContext $tenant): void
    {
        try {
            $tenant->runFor(new TenantKey('school', $this->schoolId), function () use ($machine): void {
                $assignmentIds = Assignment::query()
                    ->whereNotNull('due_at')
                    ->where('due_at', '<=', now())
                    ->pluck('id')
                    ->all();
                if ($assignmentIds === []) {
                    return;
                }
                $query = Submission::query()->where('status', 'assigned')->whereIn('assignment_id', $assignmentIds);
                if ($this->submissionIds !== null) {
                    $query->whereIn('jrn_submissions.id', $this->submissionIds);
                }
                foreach (ModelSnapshot::stringList($query->orderBy('jrn_submissions.id')->pluck('jrn_submissions.id')->all()) as $submissionId) {
                    $machine->fire(edge: 'submission.mark_late', subjectType: 'submission', subjectId: $submissionId, actorId: null);
                }
            });
        } finally {
            $tenant->clear();
        }
    }
}
