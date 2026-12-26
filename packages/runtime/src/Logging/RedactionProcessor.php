<?php

declare(strict_types=1);

namespace Edufy\Runtime\Logging;

use Edufy\Runtime\Observability\OtelPiiRedactor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/** Replaces secrets and sensitive content in log context/extra at any depth (keys compared case-insensitively). */
final class RedactionProcessor implements ProcessorInterface
{
    public const string MASK = '[redacted]';

    public const array KEYS = [
        'authorization', 'password', 'secret', 'token', 'actor_credential', 'credential', 'cookie', 'body',
        'message_body', 'content', 'prompt', 'transcript', 'transcript_fragment', 'birth_date', 'email', 'phone',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: OtelPiiRedactor::redact($record->message),
            context: $this->scrub($record->context),
            extra: $this->scrub($record->extra),
        );
    }

    /** @param array<array-key, mixed> $data @return array<array-key, mixed> */
    private function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::KEYS, true)) {
                $data[$key] = self::MASK;
            } elseif (is_string($value)) {
                $data[$key] = OtelPiiRedactor::redact($value);
            } elseif (is_array($value)) {
                $data[$key] = $this->scrub($value);
            } elseif (is_object($value) && ! $value instanceof \Throwable) {
                $data[$key] = $value instanceof \JsonSerializable ? $this->scrubValue($value->jsonSerialize()) : $this->scrub(get_object_vars($value));
            }
        }

        return $data;
    }

    private function scrubValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return OtelPiiRedactor::redact($value);
        }

        return is_array($value) ? $this->scrub($value) : $value;
    }
}
