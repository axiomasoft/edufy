<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Edufy\Kernel\Lifecycle\RetentionResult;

final readonly class RetentionMetrics
{
    public function success(string $contour, CarbonImmutable $at, RetentionResult $result): void
    {
        $record = ['contour' => $contour, 'last_success_at' => $at->toIso8601String(), ...$result->toArray()];
        Log::info('retention.success', $record);
        Cache::forever(key: 'retention:last-success:'.$contour, value: $record);
    }

    public function failure(string $contour, string $exception): void
    {
        Log::error('retention.failed', ['contour' => $contour, 'exception' => $exception]);
    }
}
