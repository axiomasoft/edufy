<?php

declare(strict_types=1);

namespace Edufy\Runtime\Logging;

use Illuminate\Support\Str;

/** Request/job-scoped correlation and trace ids shared by the middleware and the log processors. */
final class CorrelationContext
{
    private ?string $correlationId = null;

    private ?string $traceId = null;

    private ?string $spanId = null;

    private ?string $traceFlags = null;

    /** Only a uuid is accepted from the caller; anything else is replaced by a fresh id. */
    public function adopt(?string $incomingCorrelationId, ?string $traceparent = null): string
    {
        $this->correlationId = is_string($incomingCorrelationId) && Str::isUuid($incomingCorrelationId)
            ? strtolower($incomingCorrelationId)
            : (string) Str::uuid();
        $valid = $traceparent !== null && preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D', $traceparent, $parts) === 1
            && $parts[1] !== str_repeat('0', 32) && $parts[2] !== str_repeat('0', 16);
        $this->traceId = $valid ? $parts[1] : str_replace('-', '', $this->correlationId);
        if ($this->traceId === str_repeat('0', 32)) {
            $this->traceId = str_replace('-', '', (string) Str::uuid());
        }
        $this->traceFlags = $valid ? $parts[3] : '01';
        $this->spanId = self::newSpanId($valid ? $parts[2] : null);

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

    private static function newSpanId(?string $parent): string
    {
        do {
            $id = bin2hex(random_bytes(8));
        } while ($id === str_repeat('0', 16) || $id === $parent);

        return $id;
    }

    public function spanId(): ?string
    {
        return $this->spanId;
    }

    public function traceFlags(): ?string
    {
        return $this->traceFlags;
    }

    public function traceparent(): ?string
    {
        return $this->traceId === null ? null : "00-{$this->traceId}-{$this->spanId}-{$this->traceFlags}";
    }

    public function childTraceparent(): ?string
    {
        return $this->traceId === null ? null : '00-'.$this->traceId.'-'.self::newSpanId($this->spanId).'-'.$this->traceFlags;
    }

    /** @return array{correlationId: ?string, traceId: ?string, spanId: ?string, traceFlags: ?string} */
    public function snapshot(): array
    {
        return ['correlationId' => $this->correlationId, 'traceId' => $this->traceId, 'spanId' => $this->spanId, 'traceFlags' => $this->traceFlags];
    }

    /** @param array{correlationId: ?string, traceId: ?string, spanId: ?string, traceFlags: ?string} $snapshot */
    public function restore(array $snapshot): void
    {
        $this->correlationId = $snapshot['correlationId'];
        $this->traceId = $snapshot['traceId'];
        $this->spanId = $snapshot['spanId'];
        $this->traceFlags = $snapshot['traceFlags'];
    }

    public function clear(): void
    {
        $this->correlationId = $this->traceId = $this->spanId = $this->traceFlags = null;
    }
}
