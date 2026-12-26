<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use LogicException;

/** Neutral YooKassa v3 API client for Rust Billium webhooks and SPI dispatch/lookup. */
final readonly class YooKassaClient
{
    private const string API = 'https://api.yookassa.ru/v3/';

    public function __construct(private ProviderHttpEgress $egress) {}

    /**
     * @param  array<string, mixed>  $auth  `shopId` and `secretKey`
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $auth, array $body, string $idempotencyKey): array
    {
        TransactionGuard::assertTx0();
        $headers = ['Idempotence-Key' => $idempotencyKey, 'Idempotency-Key' => $idempotencyKey];
        $response = $this->egress->request('POST', self::API.ltrim($path, '/'), [
            'auth' => [$auth['shopId'], $auth['secretKey']],
            'json' => $body,
        ], $headers)->throw();
        $json = $response->json();
        if (! is_array($json)) {
            throw new LogicException('Invalid YooKassa response');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $auth  `shopId` and `secretKey`
     * @return array<string, mixed>|null
     */
    public function lookup(string $kind, string $remoteId, array $auth): ?array
    {
        TransactionGuard::assertTx0();
        $prefix = $kind === 'refund' ? 'refunds/' : 'payments/';
        try {
            $response = $this->egress->request('GET', self::API.$prefix.rawurlencode($remoteId), [
                'auth' => [$auth['shopId'], $auth['secretKey']],
            ])->throw();
            $json = $response->json();
            if (! is_array($json) || ($json['id'] ?? null) !== $remoteId) {
                return null;
            }

            return $json;
        } catch (ConnectionException|RequestException) {
            return null;
        }
    }

    /** @return array{ok: bool, status: string, amount_minor: int, currency: string, remote_id: ?string} */
    public static function parseMoney(mixed $money): array
    {
        if (! is_array($money) || ! is_string($money['value'] ?? null) || ! is_string($money['currency'] ?? null)) {
            return ['ok' => false, 'status' => 'invalid', 'amount_minor' => 0, 'currency' => 'RUB', 'remote_id' => null];
        }
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', trim($money['value']), $m) !== 1) {
            return ['ok' => false, 'status' => 'invalid', 'amount_minor' => 0, 'currency' => $money['currency'], 'remote_id' => null];
        }
        $minor = ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return ['ok' => true, 'status' => 'ok', 'amount_minor' => $minor, 'currency' => $money['currency'], 'remote_id' => null];
    }
}
