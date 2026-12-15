<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final readonly class RetentionMetrics
{
    public function success(string $contour, CarbonImmutable $at, RetentionResult $result): void
    {
        $record = ['contour' => $contour, 'last_success_at' => $at->toIso8601String(), ...$result->toArray()];
        Log::info('retention.success', $record);
        Cache::store('central')->forever(key: 'retention:last-success:'.$contour, value: $record);
    }

    public function failure(string $contour, string $exception): void
    {
        Log::error('retention.failed', ['contour' => $contour, 'exception' => $exception]);
    }
}
