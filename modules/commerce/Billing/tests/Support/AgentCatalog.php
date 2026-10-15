<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Billing\Contracts\AgentDefaultState;
use Billing\Contracts\AgentDefaultStateReader;

/**
 * C4.1: the agent catalog (ai_agents, AiAgentsSeeder) is ai/AiCore-owned. Billing reads it only through
 * AgentDefaultStateReader, so tests bind this owner double instead of seeding a foreign table: every agent code is
 * known and enabled by default (as AiCore's definitions), disable() models an agent the AI owner switched off.
 */
final class AgentCatalog implements AgentDefaultStateReader
{
    /** @var array<string, bool> */
    private array $enabled = [];

    public static function bind(): self
    {
        $catalog = new self;
        app()->instance(AgentDefaultStateReader::class, $catalog);
        app()->instance(self::class, $catalog);

        return $catalog;
    }

    public function disable(string $agentCode): void
    {
        $this->enabled[$agentCode] = false;
    }

    public function find(string $agentCode): ?AgentDefaultState
    {
        return new AgentDefaultState(id: self::idFor($agentCode), enabled: $this->enabled[$agentCode] ?? true);
    }

    public static function idFor(string $agentCode): string
    {
        $h = md5('edufy-agent:'.$agentCode);

        return sprintf('%s-%s-7%s-8%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12));
    }
}
