<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use ControLLM\Catalog\RateCardManager;
use ControLLM\Contracts\Data\CreditPolicy;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Data\SignedRateCardSnapshot;
use ControLLM\Contracts\Math\CanonicalJson;
use ControLLM\Contracts\Signing\Ed25519SnapshotSigner as PackageSigner;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Opis\JsonSchema\Validator;

final readonly class RateCardAdminService
{
    public function __construct(private RateCardManager $catalog) {}

    /** Authenticate the exact Wire representation before importing it into the package catalog. */
    public function upsert(array $signed, string $actor): void
    {
        $issuer = $signed['issuer_id'];
        $id = $signed['issuer_key_id'];
        $public = config('controllm.signature.issuers')[$issuer][$id] ?? '';
        $key = base64_decode($public, true);
        $sig = base64_decode($signed['signature_base64'], true);
        $json = $signed['canonical_snapshot_json'];
        $hash = hash('sha256', $json);
        $transcript = implode("\n", ['controllm.rate_card_snapshot.v1', $issuer, $id, $signed['issued_at'], $signed['valid_until'], $hash, $json]);
        if (! hash_equals($hash, $signed['snapshot_sha256']) || strlen($key ?: '') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($sig ?: '') !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($sig, $transcript, $key)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $card = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $schema = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/commerce/http/v1/reservations.reserve-v2.request.schema.json'), flags: JSON_THROW_ON_ERROR);
        if (! (new Validator)->validate($card, $schema->{'$defs'}->rate_card)->isValid() || CanonicalJson::encode($card) !== $json
            || $card->issuer_key_id !== $id || $card->valid_until !== $signed['valid_until']
            || new DateTimeImmutable($signed['issued_at']) > new DateTimeImmutable || new DateTimeImmutable($card->valid_until) <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Invalid);
        }
        $snapshot = self::snapshot($signed);
        DB::transaction(function () use ($snapshot, $signed, $actor) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$snapshot->cardId]);
            $existing = DB::table('cllm_rate_cards')->where('digest', $snapshot->rateCardDigest)->value('wire_envelope');
            if ($existing !== null) {
                if (json_decode($existing, true, flags: JSON_THROW_ON_ERROR)['snapshot_sha256'] !== $signed['snapshot_sha256']) {
                    throw new WireException(ErrorCode::Conflict);
                }
                return;
            }
            $native = $this->nativeSignature($snapshot, $signed['issued_at']);
            DB::selectOne("SELECT set_config('edufy.rate_card_envelope', ?, true)", [CanonicalJson::encode($signed)]);
            $this->catalog->publishRateCard($native, $actor);
            if (! DB::table('cllm_credit_policies')->where('digest', $snapshot->creditPolicyDigest)->exists()) {
                $this->catalog->publishCreditPolicy($native, $actor);
            }
        });
    }

    public static function snapshot(array $signed): RateCardSnapshot
    {
        $w = json_decode($signed['canonical_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        return new RateCardSnapshot($w['slug'], $signed['issuer_id'], $w['issuer_key_id'],
            new DateTimeImmutable($w['valid_from']), new DateTimeImmutable($w['valid_until']),
            entry: RateCardEntry::fromSnapshotArray($w['entry'], $w['currency']), creditPolicy: CreditPolicy::fromArray($w['credit_policy']),
            version: $w['version'], boundEvidence: $w['bound_evidence']);
    }

    public function nativeSignature(RateCardSnapshot $snapshot, string $issuedAt): SignedRateCardSnapshot
    {
        return (new PackageSigner)->sign($snapshot, $snapshot->issuer, $snapshot->keyId, new DateTimeImmutable($issuedAt),
            (string) config('aicore.rate_cards.secret'));
    }
}
