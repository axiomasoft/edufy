<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Http\JsonResponse;

final class HealthController
{
    public function __invoke(RuntimeSelection $selection): JsonResponse
    {
        return new JsonResponse(['status' => 'up', 'runtime' => $selection->runtime(), 'process' => $selection->process(), 'business_ready' => false]);
    }
}
