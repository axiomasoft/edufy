<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;

/**
 * Consumer side of the wire: one owner, declared operations only. Validates the request against the owner schema before sending,
 * applies the budget of the operation's timeout class (connect 500ms; total 2000ms, sensitive 8000ms), never retries automatically
 * and maps every reply to a WireResult with an explicit outcome. A connect failure is not_applied; a lost reply/timeout is unknown.
 */
final class WireClient
{
    public const BUDGETS = ['connect' => 0.5, 'default' => 2.0, 'sensitive' => 8.0];

    private ClientInterface $http;

    /** @param array{connect?: float, default?: float, sensitive?: float} $budgets */
    public function __construct(
        private readonly ContractCatalog $catalog,
        private readonly OwnerEndpoint $endpoint,
        private readonly array $budgets = self::BUDGETS,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client(['http_errors' => false, 'allow_redirects' => false]);
    }

    /**
     * C2.2: raw byte intake of an owner (files: /internal/v1/uploads/{id}/bytes) under the same service bearer.
     * Only /internal/ paths; returns the HTTP status, 0 when the owner is unreachable or the transfer timed out.
     */
    public function postBytes(string $path, string $bytes): int
    {
        if (preg_match('#^/internal/v1/[A-Za-z0-9/_.-]+$#', $path) !== 1 || str_contains($path, '..')) {
            throw new InvalidArgumentException('owner byte path must be an /internal/v1/ path');
        }
        $budget = $this->budgets + self::BUDGETS;
        try {
            return $this->http->request('POST', rtrim($this->endpoint->baseUrl, '/').$path, [
                'headers' => ['Authorization' => $this->endpoint->authorization(), 'Content-Type' => 'application/octet-stream'],
                'body' => $bytes,
                'connect_timeout' => $budget['connect'],
                'timeout' => $budget['sensitive'],
                'http_errors' => false, 'allow_redirects' => false,
            ])->getStatusCode();
        } catch (GuzzleException) {
            return 0;
        }
    }

    /** @param array<string, mixed> $payload */
    public function call(string $operationId, array $payload, CallContext $context): WireResult
    {
        $op = $this->catalog->operation($operationId);
        if ($op->owner !== $this->endpoint->owner) {
            throw new InvalidArgumentException("operation {$operationId} is not owned by {$this->endpoint->owner}");
        }
        $validator = $this->catalog->validator();
        $envelope = $context->envelope($payload, $op->isCommand());
        $wire = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $violations = $validator->validate(json_decode($wire, false, 512, JSON_THROW_ON_ERROR), $op->requestSchemaId);
        if ($violations !== []) {
            return WireResult::failure($context->operationId, null, ErrorCode::Invalid, Outcome::NotApplied, false, $violations);
        }
        $budget = $this->budgets + self::BUDGETS;
        try {
            $response = $this->http->request($op->method, rtrim($this->endpoint->baseUrl, '/').$op->path, [
                'headers' => ['Authorization' => $this->endpoint->authorization(), 'Accept' => 'application/json',
                    'Content-Type' => 'application/json', 'X-Correlation-Id' => $context->correlationId],
                'body' => $wire,
                'connect_timeout' => $budget['connect'],
                'timeout' => $op->timeoutClass === 'sensitive' ? $budget['sensitive'] : $budget['default'],
                'http_errors' => false, 'allow_redirects' => false,
            ]);
        } catch (ConnectException) {
            return WireResult::failure($context->operationId, null, ErrorCode::Unavailable, Outcome::NotApplied, true);
        } catch (GuzzleException) {
            return WireResult::failure($context->operationId, null, ErrorCode::Timeout, Outcome::Unknown, true);
        }

        $status = $response->getStatusCode();
        $replayed = $response->getHeaderLine('Edufy-Idempotent-Replay') === 'true';
        $raw = (string) $response->getBody();
        $json = json_decode($raw, false);
        $body = json_decode($raw, true);
        if ($status === $op->successStatus) {
            if (! is_array($body) || $validator->validate($json, $op->responseSchemaId) !== [] || ($body['operation_id'] ?? null) !== $context->operationId) {
                return WireResult::failure($context->operationId, $status, ErrorCode::ContractViolation, Outcome::Unknown, false);
            }

            return WireResult::success($context->operationId, $status, $body['status'], $body['revision'], $body['data'], $replayed);
        }
        if (is_array($body) && $validator->validate($json, SchemaValidator::BASE.'_shared/error.schema.json') === []) {
            $code = ErrorCode::from($body['code']);
            if ($code->http() !== $status) {
                return WireResult::failure($context->operationId, $status, ErrorCode::ContractViolation, Outcome::Unknown, false);
            }

            return WireResult::failure($context->operationId, $status, $code, Outcome::from($body['outcome']), (bool) $body['retryable'], $body['details'], $replayed);
        }
        // Not an owner wire reply (proxy/gateway page, wrong success code): a 5xx may have been applied.
        $code = ErrorCode::forHttpStatus($status);

        return WireResult::failure($context->operationId, $status, $code, $status >= 500 || $status < 400 ? Outcome::Unknown : Outcome::NotApplied, $code->retryable());
    }
}
