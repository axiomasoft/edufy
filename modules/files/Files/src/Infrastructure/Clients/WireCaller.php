<?php

declare(strict_types=1);

namespace Files\Infrastructure\Clients;

use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;

/** Builds a files→owner wire client from env. A missing endpoint fails closed (null). */
final class WireCaller
{
    public function __construct(private readonly ContractCatalog $catalog) {}

    public function client(string $owner): ?WireClient
    {
        $url = getenv('FILES_WIRE_'.strtoupper($owner).'_URL');
        $secret = getenv('FILES_WIRE_'.strtoupper($owner).'_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            $configured = config('files.wire.owners.'.$owner);
            if (is_array($configured)) {
                $url = is_string($configured['base_url'] ?? null) ? $configured['base_url'] : '';
                $secret = is_string($configured['credential'] ?? null) ? $configured['credential'] : '';
            }
        }
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }
        $testing = ! app()->environment('production');

        return new WireClient($this->catalog, new OwnerEndpoint('files', $owner, $url, $secret, $testing));
    }
}
