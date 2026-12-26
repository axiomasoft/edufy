<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Clients\Files;

use Billing\Infrastructure\Billium\Documents\DocumentRenderBindingStore;
use Closure;
use DomainException;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PersistentCurlTransport;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\ClientInterface;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class HttpDocumentVaultClient
{
    private const int CHUNK_SIZE = 8_388_608;

    /** @param Closure(): OwnerEndpoint $endpoint */
    public function __construct(
        private Closure $endpoint,
        private ContractCatalog $catalog,
        private ?ClientInterface $transport = null,
    ) {}

    public function call(string $operationId, array $payload, CallContext $context): WireResult
    {
        DocumentRenderBindingStore::assertOutsideTransaction();
        $wire = new WireClient($this->catalog, ($this->endpoint)(), http: $this->transport);

        return $wire->call(operationId: $operationId, payload: $payload, context: $context);
    }

    /**
     * @param  ?Closure(): void  $beforeRequest  Optional guard invoked before every HTTP request in the staged upload sequence (M5).
     */
    public function upload(array $payload, string $bytes, CallContext $context, ?Closure $beforeRequest = null): string
    {
        if ($beforeRequest !== null) {
            $beforeRequest();
        }
        $init = $this->call('files.documents.uploads.init', $payload + ['chunk_size_bytes' => self::CHUNK_SIZE], $context);
        $session = self::result($init);
        $id = $session['staged_upload_id'] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new RuntimeException('Files did not return a staged upload UUID');
        }
        $endpoint = ($this->endpoint)();
        $chunkUrl = $this->transferUrl($endpoint, $session['upload_chunk_url'] ?? '', $id, 'chunks', $context);
        $completeUrl = $this->transferUrl($endpoint, $session['complete_url'] ?? '', $id, 'complete', $context);
        $transport = $this->transport ?? PersistentCurlTransport::createClient();
        $options = [
            'headers' => [
                'Authorization' => $endpoint->authorization(),
                'X-Actor-Credential' => $context->actorCredential,
                'X-Correlation-Id' => $context->correlationId,
                'Accept' => 'application/json',
            ],
            'connect_timeout' => WireClient::BUDGETS['connect'],
            'timeout' => WireClient::BUDGETS['sensitive'],
            'http_errors' => false,
            'allow_redirects' => false,
        ];
        if ($init->replayed) {
            // A repeated completion succeeds for an assembled session after a lost reply.
            DocumentRenderBindingStore::assertOutsideTransaction();
            if ($beforeRequest !== null) {
                $beforeRequest();
            }
            $complete = $transport->request('POST', $completeUrl, $options);
            if ($complete->getStatusCode() === 200) {
                return $this->assembled($complete->getBody()->getContents(), $id);
            }
            $problem = json_decode($complete->getBody()->getContents(), true);
            if (! in_array($complete->getStatusCode(), [400, 422], true)
                || ($problem['details'][0]['reason'] ?? null) !== 'files.staged_upload_incomplete') {
                throw new RuntimeException('Files failed to inspect staged upload completion');
            }
        }

        $length = strlen($bytes);
        for ($offset = 0; $offset < $length; $offset += strlen($chunk)) {
            $chunk = substr($bytes, $offset, self::CHUNK_SIZE);
            DocumentRenderBindingStore::assertOutsideTransaction();
            if ($beforeRequest !== null) {
                $beforeRequest();
            }
            $response = $transport->request('PATCH', $chunkUrl, array_replace($options, [
                'headers' => $options['headers'] + [
                    'Content-Type' => 'application/offset+octet-stream',
                    'Upload-Offset' => (string) $offset,
                ],
                'body' => $chunk,
            ]));
            $received = $response->getHeaderLine('Upload-Offset');
            if ($response->getStatusCode() !== 200 || ! ctype_digit($received)
                || (int) $received < $offset + strlen($chunk) || (int) $received > $length) {
                throw new RuntimeException('Files did not acknowledge the staged chunk');
            }
        }
        DocumentRenderBindingStore::assertOutsideTransaction();
        if ($beforeRequest !== null) {
            $beforeRequest();
        }
        $complete = $transport->request('POST', $completeUrl, $options);
        if ($complete->getStatusCode() !== 200) {
            throw new RuntimeException('Files did not assemble the staged document');
        }

        return $this->assembled($complete->getBody()->getContents(), $id);
    }

    public static function result(WireResult $result): array
    {
        if (! $result->ok() || $result->pending() || ! is_array($result->data['result'] ?? null)) {
            throw new RuntimeException('Files document operation failed: '.($result->error?->value ?? 'invalid_response'));
        }

        return $result->data['result'];
    }

    private function assembled(string $body, string $id): string
    {
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (($result['status'] ?? null) !== 'assembled' || ($result['staged_upload_id'] ?? null) !== $id) {
            throw new RuntimeException('Files returned a different staged upload');
        }

        return $id;
    }

    private function transferUrl(OwnerEndpoint $endpoint, string $url, string $id, string $action, CallContext $context): string
    {
        $path = '/internal/v1/document-uploads/'.$id.'/'.$action;
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        $tenant = $context->scope['type'].':'.$context->scope['id'];
        $environment = str_ends_with($context->scope['purpose'], '.test') ? 'test' : 'live';
        if (($parts['path'] ?? null) !== $path || ($query['tenant'] ?? null) !== $tenant
            || ($query['environment'] ?? null) !== $environment) {
            throw new DomainException('Files returned a staged transfer URL outside the requested scope');
        }

        return rtrim($endpoint->baseUrl, '/').$path.'?'.http_build_query([
            'tenant' => $tenant, 'environment' => $environment,
        ], encoding_type: PHP_QUERY_RFC3986);
    }
}
