<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Clients\Government;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Identity\Application\Ports\Government\ReviewerAdmission;
use LogicException;
use SensitiveParameter;

/** Identity-local fixed sensitive header transport. Never forward browser headers, retry, or report transport exceptions. */
final readonly class ReviewerAdmissionClient implements ReviewerAdmission
{
    private ClientInterface $http;

    public function __construct(private ContractCatalog $catalog, private OwnerEndpoint $endpoint, ?ClientInterface $http = null)
    {
        if ($endpoint->caller !== 'identity' || $endpoint->owner !== 'government'
            || ! preg_match('#^https?://[^/?\#@]+(?::[0-9]+)?/?$#D', $endpoint->baseUrl)) {
            throw new LogicException('Reviewer admission requires a fixed Identity to Government origin.');
        }
        $this->http = $http ?? new Client;
    }

    public function call(string $operation, array $payload, #[SensitiveParameter] CallContext $context,
        #[SensitiveParameter] string $filesCredential): WireResult
    {
        if (! in_array($operation, ['government.vetting.approve', 'government.vetting.approval_status'], true)) {
            throw new LogicException('Unsupported reviewer action.');
        }
        $op = $this->catalog->operation($operation);
        $s = $context->operationId;
        $expectedRevision = $context->expectedRevision;
        $wire = json_encode($context->envelope($payload, $op->isCommand()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($this->catalog->validator()->validate(json_decode($wire), $op->requestSchemaId) !== []
            || preg_match('/^[A-Za-z0-9_-]{43}$/D', $filesCredential) !== 1) {
            return WireResult::failure($context->operationId, null, ErrorCode::Invalid);
        }
        try {
            $response = $this->http->request($op->method, rtrim($this->endpoint->baseUrl, '/').$op->path, [
                'headers' => ['Authorization' => $this->endpoint->authorization(), 'Accept' => 'application/json',
                    'Content-Type' => 'application/json', 'X-Correlation-Id' => $context->correlationId,
                    'X-Edufy-Files-Actor-Credential' => $filesCredential],
                'body' => $wire, 'connect_timeout' => WireClient::BUDGETS['connect'],
                'timeout' => WireClient::BUDGETS[$op->timeoutClass], 'verify' => true,
                'allow_redirects' => false, 'http_errors' => false,
            ]);
        } catch (ConnectException) {
            return WireResult::failure($context->operationId, null, ErrorCode::Unavailable, Outcome::NotApplied, true);
        } catch (GuzzleException) {
            return WireResult::failure($context->operationId, null, ErrorCode::Timeout, Outcome::Unknown, true);
        } finally {
            unset($wire, $filesCredential, $context);
        }
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $body = json_decode($raw, true);
        $json = json_decode($raw);
        if ($status === $op->successStatus) {
            $valid = is_array($body) && ($body['operation_id'] ?? null) === $s
                && $this->catalog->validator()->validate($json, $op->responseSchemaId) === [];
            $result = $body['data']['result'] ?? null;
            $valid = $valid && ($operation === 'government.vetting.approve'
                ? ($result['verification_id'] ?? null) === $payload['verification_id'] && $body['revision'] === $expectedRevision
                : ($result['approval_operation_id'] ?? null) === $payload['approval_operation_id']);
            if (! $valid) {
                return WireResult::failure($s, 503, ErrorCode::ContractViolation, Outcome::Unknown);
            }

            return WireResult::success($s, $status, $body['status'], $body['revision'], ['result' => $result],
                $response->getHeaderLine('Edufy-Idempotent-Replay') === 'true');
        }
        if (is_array($body) && $this->catalog->validator()->validate($json, SchemaValidator::BASE.'_shared/error.schema.json') === []) {
            $code = ErrorCode::from($body['code']);
            if ($code->http() === $status && ($body['operation_id'] === null || $body['operation_id'] === $s)) {
                // Details are intentionally not relayed: an owner/proxy must not echo a sensitive envelope.
                return WireResult::failure($s, $status, $code, Outcome::from($body['outcome']), $body['retryable']);
            }
        }
        $code = ErrorCode::forHttpStatus($status);

        return WireResult::failure($s, $code->http() ?? 503, $code,
            $status >= 500 || $status < 400 ? Outcome::Unknown : Outcome::NotApplied, $code->retryable());
    }

    public function __serialize(): array
    {
        throw new LogicException('Reviewer transport cannot be serialized.');
    }

    public function __debugInfo(): array
    {
        return ['transport' => 'government reviewer admission'];
    }
}
