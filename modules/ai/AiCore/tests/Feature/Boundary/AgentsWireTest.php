<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommittedRunDatabase;
use Edufy\Testing\ServiceTestCase;

final class AgentsWireTest extends ServiceTestCase
{
    use AiWireFixture, CommittedRunDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
    }

    public function test_prices_are_decimal_strings_and_unknown_codes_remain_null(): void
    {
        $this->wire('agents.read', ['agent_codes' => ['homework_check', 'unknown_agent']])->assertOk()
            ->assertJsonPath('data.agents.0.credit_price', '0.0000')->assertJsonPath('data.agents.1.credit_price', null);
    }

    public function test_batch_limits_service_bearer_and_scope_are_required(): void
    {
        $this->wire('agents.read', ['agent_codes' => []])->assertUnprocessable();
        $this->wire('agents.read', ['agent_codes' => array_map(fn ($n) => 'agent_'.$n, range(1, 51))])->assertUnprocessable();
        $this->wire('agents.read', ['agent_codes' => ['homework_check']], bearer: 'wrong')->assertUnauthorized();
        $this->wire('agents.read', ['agent_codes' => ['homework_check']], scope: [
            'type' => 'school', 'owner' => 'school', 'id' => $this->school, 'purpose' => 'agents.read',
        ])->assertForbidden();
    }
}
