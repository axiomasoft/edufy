<?php

declare(strict_types=1);

namespace AiCore\Application\Usage;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

final class CloseSourceUsageWindow
{
    public static function windows(): array
    {
        $registrations = config('aicore.usage_windows', '{}');

        return is_array($registrations) ? $registrations : json_decode($registrations, true, flags: JSON_THROW_ON_ERROR);
    }

    /** The window registration fixes the account and half-open UTC interval on both sides. */
    public function close(string $window, int $generation): array
    {
        $registration = self::windows()[$window] ?? throw new DomainException('unknown_source_window');
        $from = new DateTimeImmutable($registration['starts_at']);
        $until = new DateTimeImmutable($registration['ends_at']);
        if (! Uuid::isValid($window) || $generation < 1 || $from >= $until || empty($registration['account_ref'])) {
            throw new DomainException('invalid_source_window');
        }
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, "ai.usage.window_closed/$window/$generation")->toString();
        $keyId = (string) config('aicore.usage_window_key_id');
        $keys = json_decode((string) config('aicore.usage_window_signing_credential', '{}'), true, flags: JSON_THROW_ON_ERROR);
        $key = base64_decode($keys[$keyId] ?? '', true);
        if (! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $keyId) || strlen((string) $key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new DomainException('unknown_source_signing_key');
        }

        return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::transaction(function () use (
            $window, $generation, $from, $until, $registration, $id, $keyId, $key
        ): array {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$window]);
            $existing = DB::table('carrier_outbox')->where('name', 'ai.usage.window_closed')->where('id', $id)->value('payload');
            if ($existing !== null) {
                return json_decode($existing, true, flags: JSON_THROW_ON_ERROR);
            }
            // Drain concurrent writers before testing finality, including insertions which have not committed yet.
            DB::statement('LOCK TABLE cllm_metering_records, cllm_external_effect_intents IN SHARE MODE');
            $closed = new DateTimeImmutable(DB::scalar('SELECT clock_timestamp()'));
            if ($closed < $until) {
                throw new DomainException('source_window_open');
            }
            $calls = DB::table('cllm_metering_records')->where('attribution->account_ref', $registration['account_ref'])
                ->where('created_at', '>=', $from->format('Y-m-d H:i:s.uP'))->where('created_at', '<', $until->format('Y-m-d H:i:s.uP'));
            if ((clone $calls)->whereNotIn('state', ['settled', 'settled_conservative', 'reconciled_overdraft', 'released', 'reserve_denied'])
                ->exists()) {
                throw new DomainException('source_completeness_pending');
            }
            $effects = DB::table('cllm_external_effect_intents')->whereIn('call_id', $calls->select('call_id'))
                ->whereIn('effect_kind', ['capture', 'overdraft', 'refund']);
            if ((clone $effects)->where('status', 'pending')->exists()) {
                throw new DomainException('source_completeness_pending');
            }
            $digests = $effects->where('status', 'succeeded')->orderBy('created_at')->orderBy('id')
                ->pluck('lookup_result')
                ->map(static fn (mixed $raw): ?string => is_string($raw)
                    ? (json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['usageRevisionDigest'] ?? null)
                    : (is_array($raw) ? ($raw['usageRevisionDigest'] ?? null) : null))
                ->all();
            $payload = self::sign($window, $generation, $digests, $closed, $keyId, $key);
            DB::table('carrier_outbox')->insert(CarrierScope::columns(TenantKey::platform()) + [
                'id' => $id, 'name' => 'ai.usage.window_closed', 'schema_version' => 1, 'actor_type' => 'system',
                'owner_module' => 'AiCore', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'occurred_at' => $closed, 'next_attempt_at' => $closed, 'created_at' => $closed, 'updated_at' => $closed,
            ]);

            return $payload;
        }));
    }

    /** @param list<string> $digests Immutable input digests in producer sequence order, starting at one. */
    private static function sign(string $window, int $generation, array $digests, DateTimeImmutable $at, string $keyId, string $key): array
    {
        $leaves = [];
        foreach ($digests as $i => $digest) {
            if (! is_string($digest) || ! preg_match('/\A[0-9a-f]{64}\z/', $digest)) {
                throw new DomainException('invalid_source_fact_digest');
            }
            $leaves[] = hash('sha256', "\x00".json_encode([(string) ($i + 1), $digest], JSON_THROW_ON_ERROR), true);
        }
        while (count($leaves) > 1) {
            $parents = [];
            for ($i = 0; $i < count($leaves); $i += 2) {
                $parents[] = hash('sha256', "\x01".$leaves[$i].($leaves[$i + 1] ?? $leaves[$i]), true);
            }
            $leaves = $parents;
        }
        $empty = json_encode(['ai.usage.window_closed.empty.v1', $window, $generation, 0], JSON_THROW_ON_ERROR);
        $payload = [
            'closed_at' => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'empty_window_proof_digest' => $digests === [] ? hash('sha256', $empty) : null,
            'facts_count' => count($digests), 'facts_merkle_digest' => $digests === [] ? null : bin2hex($leaves[0]),
            'key_id' => $keyId, 'producer_seq_watermark' => count($digests), 'source_generation' => $generation, 'window_id' => $window,
        ];
        $payload['signature'] = base64_encode(sodium_crypto_sign_detached(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $key));

        return $payload;
    }
}
