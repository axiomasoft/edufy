<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\TransportSharing;

final class PersistentCurlTransport
{
    public const array SHARED_LOCK_DATA = [\CURL_LOCK_DATA_DNS, \CURL_LOCK_DATA_CONNECT];

    public static function createClient(array $config = []): ClientInterface
    {
        $curlOptions = $config['curl'] ?? [];
        if (function_exists('curl_share_init_persistent')) {
            $share = curl_share_init_persistent(self::SHARED_LOCK_DATA);
            if (! isset($config['handler']) && class_exists(TransportSharing::class)) {
                // Newer Guzzle rejects request-level CURLOPT_SHARE. Bind the same handle to its cURL factory.
                $factory = new CurlFactory(3, TransportSharing::PERSISTENT_REQUIRE, $share);
                $config['handler'] = HandlerStack::create(new CurlHandler(['handle_factory' => $factory]));
                unset($curlOptions[\CURLOPT_SHARE]);
            } else {
                $curlOptions[\CURLOPT_SHARE] = $share;
            }
        }

        return new Client(array_merge(['http_errors' => false, 'allow_redirects' => false], $config, ['curl' => $curlOptions]));
    }
}
