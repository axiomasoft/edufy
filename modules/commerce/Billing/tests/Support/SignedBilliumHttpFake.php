<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Accredify\JsonCanonicalize\JCS;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billium\Laravel\Wire\SignatureKeys;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;

/**
 * Ed25519-signed HTTP fake for Billium-Rust `SignedTransport` tests.
 *
 * Responses are canonicalized via RFC 8785 (JCS) and signed with a real Ed25519
 * server keypair so `SignedTransport` verifies real detached signatures end-to-end.
 */
final class SignedBilliumHttpFake
{
    public readonly string $clientKid;

    public readonly string $clientSeedHex;

    public readonly string $serverKid;

    public readonly string $serverPublicKeyHex;

    private readonly SignatureKeys $serverSigner;

    public readonly Factory $http;

    /** @var list<Request> */
    public array $requests = [];

    public function __construct(
        public readonly string $origin = 'http://127.0.0.1:18080',
        public readonly string $tenant = 'edufy',
        public readonly string $installationRef = 'edufy-test',
        public readonly string $environment = 'test',
        public readonly string $defaultSellerRef = 'seller:edufy_platform',
        ?Closure $handler = null,
    ) {
        $this->clientKid = 'edufy-client-test';
        $this->serverKid = 'billium-server-test';
        $clientSeed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $serverSeed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $clientKp = sodium_crypto_sign_seed_keypair($clientSeed);
        $serverKp = sodium_crypto_sign_seed_keypair($serverSeed);

        $this->clientSeedHex = sodium_bin2hex($clientSeed);
        $serverSeedHex = sodium_bin2hex($serverSeed);
        $clientPubHex = sodium_bin2hex(sodium_crypto_sign_publickey($clientKp));
        $this->serverPublicKeyHex = sodium_bin2hex(sodium_crypto_sign_publickey($serverKp));

        $this->serverSigner = new SignatureKeys(
            $this->serverKid,
            $serverSeedHex,
            $this->clientKid,
            $clientPubHex,
            'request',
        );

        $factory = new Factory;
        $self = $this;
        $factory->fake(static function (Request $request) use ($self, $handler) {
            $self->requests[] = $request;
            $result = $handler !== null ? $handler($request, $self) : ['ok' => true];
            if ($result instanceof Response || $result instanceof PromiseInterface) {
                return $result;
            }
            $status = 200;
            $body = $result;
            $contentType = 'application/json';
            if (is_array($result) && isset($result['__status'], $result['__body'])) {
                $status = (int) $result['__status'];
                $body = $result['__body'];
                $contentType = (string) ($result['__content_type'] ?? ($status >= 400 ? 'application/problem+json' : 'application/json'));
            }

            return $self->signedResponse($body, $status, $contentType);
        });
        $this->http = $factory;
    }

    /** @param array<string, mixed> $body */
    public function signedResponse(array $body, int $status = 200, string $contentType = 'application/json'): PromiseInterface
    {
        $canonical = (new JCS)->canonicalizeValue($body);
        $signature = $this->serverSigner->sign($canonical);

        return Factory::response($canonical, $status, [
            'Content-Type' => $contentType,
            SignatureKeys::HEADER => $signature,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    public function config(array $overrides = []): EdufyBilliumRustConfig
    {
        return EdufyBilliumRustConfig::fromConfig(array_replace_recursive([
            'engine' => EdufyBilliumRustConfig::ENGINE_RUST,
            'origin' => $this->origin,
            'tenant' => $this->tenant,
            'installation_ref' => $this->installationRef,
            'environment' => $this->environment,
            'client_kid' => $this->clientKid,
            'client_seed' => $this->clientSeedHex,
            'server_kid' => $this->serverKid,
            'server_public_key' => $this->serverPublicKeyHex,
            'default_seller_ref' => $this->defaultSellerRef,
            'default_authority_epoch' => 1,
            'outgoing_enabled' => false,
            'shadow_only' => false,
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    public function installIntoConfig(array $overrides = []): void
    {
        config([
            'billium_rust' => array_replace_recursive([
                'engine' => EdufyBilliumRustConfig::ENGINE_RUST,
                'origin' => $this->origin,
                'tenant' => $this->tenant,
                'installation_ref' => $this->installationRef,
                'environment' => $this->environment,
                'client_kid' => $this->clientKid,
                'client_seed' => $this->clientSeedHex,
                'server_kid' => $this->serverKid,
                'server_public_key' => $this->serverPublicKeyHex,
                'default_seller_ref' => $this->defaultSellerRef,
                'default_authority_epoch' => 1,
            ], $overrides),
        ]);
    }
}
