<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Assets;

use Closure;
use Commerz\Ports\Assets\Contracts\AssetResolverPort;
use Commerz\Ports\Assets\Data\AssetRef;
use Commerz\Ports\Assets\Data\ResolvedAsset;
use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class VaulterAssetResolver implements AssetResolverPort
{
    public const string OPERATION = 'files.commerce_assets.issue_read_grant';

    /** @param Closure(): ?array{store_id: string, channel_id: string, scope_type: string, scope_id: ?string, credential: string} $storefront */
    public function __construct(private WireClient $files, private Closure $storefront) {}

    public function resolve(AssetRef $asset, ?string $variant = null): ?ResolvedAsset
    {
        return $this->resolveMany([$asset], $variant)[(string) $asset] ?? null;
    }

    public function resolveMany(array $assets, ?string $variant = null): array
    {
        $this->assertOutsideTransaction();
        $scope = ($this->storefront)();
        if ($scope === null || $variant !== null) {
            return [];
        }

        $resolved = [];
        foreach ($assets as $asset) {
            $result = $this->grant($asset, $scope, 120);
            if ($result !== null) {
                $resolved[(string) $asset] = $result;
            }
        }

        return $resolved;
    }

    public function signedUrl(AssetRef $asset, DateTimeImmutable $expiresAt, ?string $variant = null): ?string
    {
        $this->assertOutsideTransaction();
        $ttl = min(120, $expiresAt->getTimestamp() - time() - 1);
        $scope = ($this->storefront)();

        return $scope !== null && $ttl > 0 && $variant === null
            ? $this->grant($asset, $scope, $ttl, $expiresAt)?->url
            : null;
    }

    /** @param array{store_id: string, channel_id: string, scope_type: string, scope_id: ?string, credential: string} $scope */
    private function grant(AssetRef $asset, array $scope, int $ttl, ?DateTimeImmutable $notAfter = null): ?ResolvedAsset
    {
        [$node, $revision] = explode('/', $asset->id, 2) + [1 => null];
        if ($asset->type !== 'vaulter' || ! Str::isUuid($node) || ($revision !== null && ! Str::isUuid($revision))) {
            return null;
        }

        $payload = [
            'asset_node_id' => strtolower($node),
            'store_id' => $scope['store_id'],
            'channel_id' => $scope['channel_id'],
            'ttl_seconds' => $ttl,
        ];
        if ($revision !== null) {
            $payload['revision_id'] = strtolower($revision);
        }

        $this->assertOutsideTransaction();
        $reply = $this->files->call(operationId: self::OPERATION, payload: $payload, context: new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: [
                'type' => $scope['scope_type'],
                'owner' => 'files',
                'id' => $scope['scope_id'],
                'purpose' => 'commerce_assets.issue_read_grant',
            ],
            actorCredential: $scope['credential'],
        ));
        $result = $reply->data['result'] ?? null;
        if (! $reply->ok() || $reply->pending() || ! is_array($result)
            || $result['node_id'] !== $payload['asset_node_id']
            || ($revision !== null && $result['revision_id'] !== $payload['revision_id'])) {
            return null;
        }

        $now = new DateTimeImmutable;
        $expiry = new DateTimeImmutable($result['expires_at']);
        if ($expiry <= $now || $expiry > $now->modify("+{$ttl} seconds")
            || ($notAfter !== null && $expiry > $notAfter)
            || strlen($result['stream_url']) > 2048
            || ! in_array(parse_url($result['stream_url'], PHP_URL_SCHEME), ['https', 'http'], true)) {
            return null;
        }

        return new ResolvedAsset($asset, $result['stream_url'], $result['content_type'], $result['size_bytes']);
    }

    private function assertOutsideTransaction(): void
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() > 0) {
                throw new LogicException('Commerce asset grants require an open network boundary outside SQL transactions.');
            }
        }
    }
}
