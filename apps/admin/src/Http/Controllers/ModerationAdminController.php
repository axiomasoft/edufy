<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\StaffIdentityRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class ModerationAdminController
{
    public function __construct(private StaffIdentityRelay $relay) {}

    public function __invoke(Request $request): JsonResponse
    {
        return $this->relay->forward($request);
    }
}
