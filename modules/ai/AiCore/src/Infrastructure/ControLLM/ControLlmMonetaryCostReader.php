<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use Illuminate\Support\Facades\DB;

final class ControLlmMonetaryCostReader implements ProviderMonetaryCostPort
{
    public function resolveExecutionMonetaryCost(string $schoolId, string $executionId, ?string $model, int $tokensIn, int $tokensOut): array
    {
        $row = DB::table('ai_run_executions as e')->join('cllm_metering_records as m', 'm.external_reservation_ref', '=', DB::raw('e.provider_reservation_id::text'))
            ->where('e.school_id', $schoolId)->where('m.tenant_ref', $schoolId)->where('e.id', $executionId)->where('m.model', $model)
            ->whereNotNull('m.confirmed_provider_cost_amount')->first(['m.confirmed_provider_cost_amount', 'm.provider_currency']);

        return $row === null ? ['status' => 'unknown', 'amount' => null, 'currency' => null, 'basis' => null]
            : ['status' => 'actual', 'amount' => $row->confirmed_provider_cost_amount, 'currency' => $row->provider_currency, 'basis' => 'controllm'];
    }
}
