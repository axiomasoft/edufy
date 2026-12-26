<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Relay;

use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SourceWindowCloseConsumer
{
    public function handle(EventEnvelopeData $event): string
    {
        if ($event->name !== 'ai.usage.window_closed' || $event->schemaVersion !== 1) {
            throw new DomainException('unexpected_source_event');
        }

        return $this->receive($event->payload);
    }

    public function receive(array $payload): string
    {
        $keys = json_decode((string) config('tariffler.source_verification_keys'), true, flags: JSON_THROW_ON_ERROR);
        self::verify($payload, $keys);
        $key = self::key($payload['window_id'], $payload['source_generation']);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $deliveries = DB::connection('commerce')->table('trf_manifest_deliveries');
        if ($deliveries->insertOrIgnore($key + ['receipt_ref' => $json]) === 1) {
            return 'awaiting_facts';
        }
        $prior = json_decode($deliveries->where($key)->soleValue('receipt_ref'), true, flags: JSON_THROW_ON_ERROR);
        ksort($prior, SORT_STRING);
        ksort($payload, SORT_STRING);
        if ($prior !== $payload) {
            throw new DomainException('source_close_conflict');
        }

        return 'duplicate';
    }

    public static function key(string $window, int $generation): array
    {
        return ['space_id' => config('tariffler.space_id'), 'manifest_id' => $window, 'destination' => 'ai.close.'.$generation];
    }

    public static function verify(array $payload, array $trustedKeys): void
    {
        $signature = base64_decode($payload['signature'] ?? '', true);
        unset($payload['signature']);
        ksort($payload, SORT_STRING);
        if (array_keys($payload) !== ['closed_at', 'empty_window_proof_digest', 'facts_count', 'facts_merkle_digest',
            'key_id', 'producer_seq_watermark', 'source_generation', 'window_id']
            || ! is_string($payload['key_id']) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $payload['key_id'])
            || ! Str::isUuid($payload['window_id']) || ! is_int($payload['source_generation']) || $payload['source_generation'] < 1
            || ! is_int($payload['facts_count']) || $payload['facts_count'] < 0
            || $payload['producer_seq_watermark'] !== $payload['facts_count']
            || ! is_string($payload['closed_at']) || ! preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?Z\z/', $payload['closed_at'])) {
            throw new DomainException('invalid_source_close');
        }
        new DateTimeImmutable($payload['closed_at']);
        $key = base64_decode($trustedKeys[$payload['key_id']] ?? '', true);
        if (strlen((string) $key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen((string) $signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $key)) {
            throw new DomainException('invalid_source_signature');
        }
        $empty = json_encode(['ai.usage.window_closed.empty.v1', $payload['window_id'], $payload['source_generation'], 0], JSON_THROW_ON_ERROR);
        $valid = $payload['facts_count'] === 0
            ? $payload['facts_merkle_digest'] === null && $payload['empty_window_proof_digest'] === hash('sha256', $empty)
            : $payload['empty_window_proof_digest'] === null && is_string($payload['facts_merkle_digest'])
                && preg_match('/\A[0-9a-f]{64}\z/', $payload['facts_merkle_digest']);
        if (! $valid) {
            throw new DomainException('invalid_source_digest');
        }
    }
}
