<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use AiCore\Infrastructure\Unavailable\PlatformRetentionHoldFacts;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class AiTaskPayloadRetentionPolicy extends OwnerFrameSqlExemption implements RetentionPolicy
{
    /** @var list<string> */
    private const PRESCREEN_AGENTS = [
        AgentCode::Moderation->value,
        AgentCode::Crisis->value,
    ];

    private const TASK_GROUPS_SQL = <<<'SQL'
        SELECT t.agent_code, MAX(p.created_at) AS newest
        FROM ai."%s" p
        LEFT JOIN ai.ai_tasks t ON t.id = p.ai_task_id
        GROUP BY t.agent_code
        SQL;

    public function __construct(
        private readonly PartitionRetentionPort|false|null $partitions = null,
        private readonly RetentionDays|false|null $retention = null,
        private readonly RetentionHoldFacts|false|null $holds = null,
    ) {}

    public function model(): string
    {
        return AiTaskPayload::class;
    }

    public function mechanism(): string
    {
        return 'detach-drop';
    }

    public function settingKey(): string
    {
        return 'privacy.ai_task_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention', 'task_contour', 'legal_hold'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        OwnerAdmission::require('ai.infrastructure.lifecycle.aitaskpayloadretentionpolicy.purge');

        return OwnerAdmission::resolve($this->partitions, PartitionRetentionPort::class)->purge(
            parent: (new AiTaskPayload)->getTable(),
            at: $at,
            guard: function (string $partition, CarbonImmutable $upper, CarbonImmutable $at): ?string {
                if (! preg_match('/^[a-z_][a-z0-9_]*$/D', $partition) || strlen($partition) > 63) {
                    throw new LogicException('Unsafe AI partition identifier.');
                }
                $retention = OwnerAdmission::resolve($this->retention, RetentionDays::class);
                $confirmDays = $retention->days(key: 'privacy.ai_task_retention_days');
                $prescreenDays = $retention->days(key: 'privacy.ai_prescreen_retention_days');
                $minDays = min($confirmDays, $prescreenDays);
                if ($upper > $at->subDays($minDays)) {
                    return 'retention';
                }

                foreach ($this->taskGroups($partition) as $group) {
                    if ($group->agent_code === null) {
                        return 'task_contour';
                    }
                    $days = in_array($group->agent_code, self::PRESCREEN_AGENTS, true) ? $prescreenDays : $confirmDays;
                    if ($upper > $at->subDays($days) || CarbonImmutable::parse($group->newest) >= $at->subDays($days)) {
                        return 'retention';
                    }
                }

                return $this->holdReason($partition);
            },
        );
    }

    /** @return list<object{agent_code:?string,newest:string}> */
    private function taskGroups(string $partition): array
    {
        return DB::select(sprintf(self::TASK_GROUPS_SQL, $partition));
    }

    protected function selectFramePrefixes(): array
    {
        return [];
    }

    /** The platform maintenance guard needs a contour aggregate across all schools in this child. */
    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        if (! preg_match('/FROM ai\."([a-z_][a-z0-9_]*)"/', $sql, $child) || $sql !== sprintf(self::TASK_GROUPS_SQL, $child[1])) {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === self::class && ($frame['function'] ?? '') === 'taskGroups') {
                return true;
            }
        }

        return false;
    }

    private function holdReason(string $partition): ?string
    {
        try {
            $holds = OwnerAdmission::resolve($this->holds, RetentionHoldFacts::class);
            if ($holds instanceof PlatformRetentionHoldFacts) {
                return 'capability_unavailable';
            }
            foreach (DB::table('ai.'.$partition)->select(['id', 'ai_task_id'])->cursor() as $row) {
                $reason = $holds->skipReason(AiTaskPayload::class, $row->id)
                    ?? $holds->skipReason(AiTask::class, $row->ai_task_id);
                if ($reason !== null) {
                    return $reason;
                }
            }
        } catch (CapabilityUnavailable|BindingResolutionException) {
            return 'capability_unavailable';
        }

        return null;
    }
}
