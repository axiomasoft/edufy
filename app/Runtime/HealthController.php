<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Http\JsonResponse;

final class HealthController
{
    public function __invoke(RuntimeSelection $selection): JsonResponse
    {
        if (getenv('EDUFY_A2_TRACE') === '1') {
            $app = app();
            if (! $app instanceof RuntimeApplication || $app->selection !== $selection) {
                throw new \LogicException('Composition observation needs the selected runtime application.');
            }

            return new JsonResponse(CompositionObservation::collect($app));
        }

        return new JsonResponse(['status' => 'up', 'runtime' => $selection->runtime(), 'process' => $selection->process(), 'business_ready' => false]);
    }
}
