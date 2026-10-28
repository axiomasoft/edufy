<?php

declare(strict_types=1);

namespace Edufy\Runtime\Logging;

use Illuminate\Support\Str;

/** Request/job-scoped correlation and trace ids shared by the middleware and the log processors. */
final class CorrelationContext
{
    private ?string $correlationId = null;

    private ?string $traceId = null;

    /** Only a uuid is accepted from the caller; anything else is replaced by a fresh id. */
    public function adopt(?string $incomingCorrelationId, ?string $traceparent = null): string
    {
        $this->correlationId = is_string($incomingCorrelationId) && Str::isUuid($incomingCorrelationId)
            ? strtolower($incomingCorrelationId)
            : (string) Str::uuid();
        $this->traceId = is_string($traceparent) && preg_match('/^00-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}$/D', $traceparent, $m) === 1 && $m[1] !== str_repeat('0', 32)
            ? $m[1]
            : str_replace('-', '', $this->correlationId);

        return $this->correlationId;
    }

    public function correlationId(): ?string
    {
        return $this->correlationId;
    }

    public function traceId(): ?string
    {
        return $this->traceId;
    }

    public function clear(): void
    {
        $this->correlationId = $this->traceId = null;
    }
}
