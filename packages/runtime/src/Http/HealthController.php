<?php

declare(strict_types=1);

namespace Edufy\Runtime\Http;

use Edufy\Runtime\ServiceIdentity;
use Illuminate\Http\JsonResponse;

/** Liveness only: says nothing about owners/business readiness. */
final class HealthController
{
    public function __invoke(ServiceIdentity $service): JsonResponse
    {
        return new JsonResponse(['status' => 'up', 'service' => $service->id]);
    }
}
