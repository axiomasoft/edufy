<?php

declare(strict_types=1);

namespace Edufy\Runtime\Http;

use Edufy\Kernel\Problem\DomainProblem;
use Edufy\Runtime\Observability\OtelPiiRedactor;

/**
 * Multi-channel RFC 9457 Problem projector (REST, signed Wire, MCP).
 */
final readonly class ProblemProjector
{
    public function __construct(private string $urnPrefix = 'urn:app:error:') {}

    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function toRfc9457(DomainProblem $problem, ?string $operationId = null, ?string $correlationId = null): array
    {
        $payload = [
            'type' => $problem->problemType($this->urnPrefix),
            'title' => str_replace('_', ' ', ucfirst($problem->category->value)),
            'status' => $problem->httpStatus(),
            'code' => $problem->errorCode,
            'detail' => OtelPiiRedactor::redact($problem->getMessage()),
            'retryable' => $problem->isRetryable(),
        ];

        if ($problem->legacyV1Code() !== null) {
            $payload['legacy_error_code'] = $problem->legacyV1Code();
        }
        if ($operationId !== null) {
            $payload['operation_id'] = $operationId;
        }
        if ($correlationId !== null) {
            $payload['correlation_id'] = $correlationId;
        }
        if ($problem->violations !== []) {
            $payload['violations'] = array_map(static fn ($v): array => $v->toArray(), $problem->violations);
        }

        return $payload;
    }

    /** @return array{isError: true, content: list<array{type: string, text: string}>} */
    #[\NoDiscard]
    public function toMcpError(DomainProblem $problem): array
    {
        return [
            'isError' => true,
            'content' => [[
                'type' => 'text',
                'text' => json_encode($this->toRfc9457($problem), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
        ];
    }
}
