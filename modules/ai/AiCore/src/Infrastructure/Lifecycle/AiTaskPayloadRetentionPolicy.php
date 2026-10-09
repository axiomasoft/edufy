<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiTaskPayload;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use AiCore\Application\Ports\Platform\RetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

final readonly class AiTaskPayloadRetentionPolicy implements RetentionPolicy
{
    /** @var list<string> */
    private const PRESCREEN_AGENTS = [
        AgentCode::Moderation->value,
        AgentCode::Crisis->value,
    ];

    public function __construct(
        private PartitionRetentionPort|false|null $partitions = null,
        private RetentionDays|false|null $retention = null,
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
        return ['effective_retention', 'task_contour'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.lifecycle.aitaskpayloadretentionpolicy.purge');
        $confirmDays = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \AiCore\Application\Ports\Platform\RetentionDays::class)->days(key: 'privacy.ai_task_retention_days');
        $prescreenDays = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \AiCore\Application\Ports\Platform\RetentionDays::class)->days(key: 'privacy.ai_prescreen_retention_days');

        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->partitions, \AiCore\Application\Ports\Platform\PartitionRetentionPort::class)->purge(
            parent: (new AiTaskPayload)->getTable(),
            at: $at,
            guard: function (string $partition, CarbonImmutable $upper, CarbonImmutable $at) use ($confirmDays, $prescreenDays): ?string {
                $minDays = min($confirmDays, $prescreenDays);
                if ($upper > $at->subDays($minDays)) {
                    return 'retention';
                }

                $prescreenList = implode(',', array_map(
                    fn (string $code): string => "'{$code}'",
                    self::PRESCREEN_AGENTS,
                ));

                /** @var list<object{agent_code:string,newest:string}> $groups */
                $groups = DB::select(<<<SQL
                    SELECT t.agent_code, MAX(p.created_at) AS newest
                    FROM "{$partition}" p
                    INNER JOIN ai_tasks t ON t.id = p.ai_task_id
                    GROUP BY t.agent_code
                    SQL);

                foreach ($groups as $group) {
                    $days = in_array($group->agent_code, self::PRESCREEN_AGENTS, true) ? $prescreenDays : $confirmDays;
                    if ($upper > $at->subDays($days) || CarbonImmutable::parse($group->newest) >= $at->subDays($days)) {
                        return 'retention';
                    }
                }

                return null;
            },
        );
    }
}
