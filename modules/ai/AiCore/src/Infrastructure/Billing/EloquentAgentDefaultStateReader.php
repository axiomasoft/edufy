<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Billing;

use AiCore\Domain\Models\AiAgent;
use AiCore\Application\Ports\Commerce\AgentDefaultState;
use AiCore\Application\Ports\Commerce\AgentDefaultStateReader;

final readonly class EloquentAgentDefaultStateReader implements AgentDefaultStateReader
{
    public function find(string $agentCode): ?AgentDefaultState
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.billing.eloquentagentdefaultstatereader.find');
        $agent = AiAgent::query()->where('code', $agentCode)->first();
        if ($agent === null) {
            return null;
        }

        return new AgentDefaultState(
            id: $agent->id,
            enabled: $agent->is_active && $agent->default_enabled,
        );
    }
}
