<?php

declare(strict_types=1);

namespace AiCore\Presentation\Internal;

use AiCore\Domain\Models\AiAgent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;

final readonly class AgentsHandlers
{
    public function __construct(private TenantContext $tenant) {}

    public function read(OperationRequest $request): HandlerResult
    {
        RunScope::key($request);

        return $this->tenant->runFor(TenantKey::platform(), function () use ($request): HandlerResult {
            $prices = AiAgent::query()->whereIn('code', $request->payload['agent_codes'])->pluck('credit_price', 'code');
            $agents = [];
            foreach ($request->payload['agent_codes'] as $code) {
                $agents[] = ['agent_code' => $code, 'credit_price' => $prices->get($code)];
            }

            return new HandlerResult(['agents' => $agents]);
        });
    }
}
