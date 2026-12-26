<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use ControLlm\Application\Metering\Signing\Ed25519SnapshotVerifier;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;

final readonly class RateCardManager
{
    public function __construct(
        private ConnectionInterface $db,
    ) {}

    public function publishRateCard(SignedRateCardSnapshot $signed, string $actor): string
    {
        $decoded = json_decode($signed->canonicalSnapshotJson, true, flags: JSON_THROW_ON_ERROR);
        $entry = $decoded['entry'] ?? [];
        $model = new ModelSpec((string) ($entry['provider'] ?? ''), (string) ($entry['model'] ?? ''));
        $currency = (string) ($entry['provider_currency'] ?? $decoded['currency'] ?? 'USD');
        $scale = (int) ($decoded['credit_policy']['credit_scale'] ?? 4);
        $issuers = self::trustedIssuers();
        $snapshot = (new Ed25519SnapshotVerifier($issuers))->verify($signed, $model, $currency, $scale, new DateTimeImmutable);

        $id = Uuid::uuid7()->toString();
        $this->db->table('cllm_rate_cards')->insert([
            'id' => $id,
            'slug' => $snapshot->cardId,
            'version' => $snapshot->version,
            'digest' => $snapshot->rateCardDigest,
            'issuer' => $signed->issuerId,
            'key_id' => $signed->issuerKeyId,
            'currency' => $currency,
            'valid_from' => RateCardSnapshot::timestamp($snapshot->validFrom),
            'valid_until' => RateCardSnapshot::timestamp($snapshot->validUntil),
            'entries_json' => CanonicalJson::encode(['entry' => $snapshot->entry->toSnapshotArray()]),
            'signed_envelope' => CanonicalJson::encode($signed->toArray()),
            'published_by' => $actor,
        ]);

        return $id;
    }

    public function publishCreditPolicy(SignedRateCardSnapshot $signed, string $actor): string
    {
        $decoded = json_decode($signed->canonicalSnapshotJson, true, flags: JSON_THROW_ON_ERROR);
        $policyArr = (array) ($decoded['credit_policy'] ?? []);
        $policy = CreditPolicy::fromArray($policyArr);
        $digest = CanonicalJson::hash($policy->toArray());

        $id = Uuid::uuid7()->toString();
        $this->db->table('cllm_credit_policies')->insert([
            'id' => $id,
            'digest' => $digest,
            'version' => $policy->policyRevision,
            'conversion_mode' => $policy->conversionMode->value,
            'credit_scale' => $policy->creditScale,
            'policy_json' => CanonicalJson::encode($policy->toArray()),
            'published_by' => $actor,
        ]);

        return $id;
    }

    public function loadByDigest(string $digest): ?RateCardSnapshot
    {
        $row = $this->db->table('cllm_rate_cards')->where('digest', $digest)->first();
        if ($row === null) {
            return null;
        }
        $env = json_decode((string) $row->signed_envelope, true, flags: JSON_THROW_ON_ERROR);
        $decoded = json_decode((string) $env['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);

        return new RateCardSnapshot(
            cardId: (string) ($decoded['card_id'] ?? $decoded['slug'] ?? $row->slug),
            issuer: (string) $row->issuer,
            keyId: (string) $row->key_id,
            validFrom: new DateTimeImmutable((string) $row->valid_from),
            validUntil: new DateTimeImmutable((string) $row->valid_until),
            entry: RateCardEntry::fromSnapshotArray((array) $decoded['entry'], (string) $row->currency),
            creditPolicy: CreditPolicy::fromArray((array) $decoded['credit_policy']),
            version: (int) $row->version,
            boundEvidence: (string) ($decoded['bound_evidence'] ?? 'rate_card'),
        );
    }

    /** @return array<string, array<string, string>> */
    public static function trustedIssuers(): array
    {
        if (! function_exists('config')) {
            return [];
        }
        $configured = config('aicore.controllm.signature.issuers', config('controllm.signature.issuers', []));

        return is_array($configured) ? $configured : [];
    }
}
