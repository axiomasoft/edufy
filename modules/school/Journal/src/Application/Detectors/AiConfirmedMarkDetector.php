<?php

declare(strict_types=1);

namespace Journal\Application\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Mark;

/**
 * C1.1: the AI task attestation belongs to the ai service. The detector asks it through the AgentTaskReader port
 * (ai.agent_task_reader.is_attested) instead of reading ai_tasks; until the ai owner serves it (C4.2) the port
 * fails closed with CapabilityUnavailable for every AI-origin mark that names a task.
 */
final readonly class AiConfirmedMarkDetector
{
    public function __construct(private TenantContext $tenant, private AgentTaskReader $tasks) {}

    /**
     * @return list<string> AI-origin marks whose ai_task_id is missing or not attested by the ai owner.
     */
    public function markIds(): array
    {
        $this->tenant->key()->storedId() ?? throw new JournalException('Нужен контекст школы.');

        $withoutTask = Mark::query()
            ->where('jrn_marks.source', 'ai_confirmed')
            ->whereNull('jrn_marks.ai_task_id')
            ->pluck('jrn_marks.id')
            ->all();

        $unattested = [];
        foreach (Mark::query()->where('jrn_marks.source', 'ai_confirmed')->whereNotNull('jrn_marks.ai_task_id')->get(['id', 'ai_task_id']) as $mark) {
            if (! $this->tasks->isAttested((string) $mark->ai_task_id)) {
                $unattested[] = $mark->id;
            }
        }

        $ids = [...$withoutTask, ...$unattested];
        sort($ids);

        return ModelSnapshot::stringList($ids);
    }
}
