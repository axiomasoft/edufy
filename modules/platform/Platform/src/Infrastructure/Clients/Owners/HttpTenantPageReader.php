<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Clients\Owners;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireConfigurationError;
use Edufy\Wire\WireException;
use GuzzleHttp\ClientInterface;

/** No fallback, projection, retry or owner callback. Each read returns one validated owner page. */
final readonly class HttpTenantPageReader
{
    public function __construct(private ContractCatalog $catalog, private ?ClientInterface $http = null) {}

    /** @return array{tenants: list<array{id: string, is_active: bool}>, next_after_id: ?string} */
    public function read(string $owner, ?string $afterId, int $limit, CallContext $context): array
    {
        $endpoint = config('platform.wire.tenant_owners.'.$owner, []);
        $url = $endpoint['url'] ?? null;
        $credential = $endpoint['credential'] ?? null;
        if (! is_string($url) || $url === '' || ! is_string($credential) || strlen($credential) < 32) {
            throw new WireException(ErrorCode::Unavailable);
        }
        try {
            $client = new WireClient($this->catalog, new OwnerEndpoint('platform', $owner, $url, $credential,
                ! app()->environment('production') && ($endpoint['testing'] ?? false) === true), http: $this->http);
        } catch (WireConfigurationError) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $reply = $client->call($owner.'.tenants.read', ['after_id' => $afterId, 'limit' => $limit], $context);
        if (! $reply->ok()) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $page = $reply->data['result'];
        $rows = $page['tenants'];
        if (count($rows) > $limit) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $last = $afterId === null ? null : strtolower($afterId);
        foreach ($rows as $row) {
            $id = strtolower($row['id']);
            if ($last !== null && strcmp($id, $last) <= 0) {
                throw new WireException(ErrorCode::Unavailable);
            }
            $last = $id;
        }
        if ($page['next_after_id'] !== null
            && (count($rows) !== $limit || strtolower($page['next_after_id']) !== $last)) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return $page;
    }
}
