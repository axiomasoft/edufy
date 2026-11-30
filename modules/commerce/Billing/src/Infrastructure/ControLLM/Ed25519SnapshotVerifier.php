<?php

declare(strict_types=1);

namespace Billing\Infrastructure\ControLLM;

use ControLLM\Contracts\Math\CanonicalJson;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Opis\JsonSchema\Validator;

final class Ed25519SnapshotVerifier
{
    public function verify(array $signed, array $allowedModels, ?array $issuers = null, ?DateTimeImmutable $now = null): array
    {
        $issuers ??= [env('CONTROLLM_ISSUER_ID', 'edufy-ai-core') => [
            env('CONTROLLM_ISSUER_KEY_ID', 'rc-ed25519-2026-q4') => env('CONTROLLM_ED25519_PUBLIC_CREDENTIAL', ''),
        ]];
        $key = base64_decode($issuers[$signed['issuer_id']][$signed['issuer_key_id']] ?? '', true);
        $signature = base64_decode($signed['signature_base64'], true);
        $json = $signed['canonical_snapshot_json'];
        $hash = hash('sha256', $json);
        $transcript = implode("\n", ['controllm.rate_card_snapshot.v1', $signed['issuer_id'], $signed['issuer_key_id'],
            $signed['issued_at'], $signed['valid_until'], $hash, $json]);
        if (! hash_equals($signed['snapshot_sha256'], $hash) || strlen($key ?: '') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature ?: '') !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($signature, $transcript, $key)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $card = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $contract = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/commerce/http/v1/reservations.reserve-v2.request.schema.json'),
            flags: JSON_THROW_ON_ERROR);
        $schema = $contract->{'$defs'}->rate_card;
        $now ??= new DateTimeImmutable;
        if (! (new Validator)->validate($card, $schema)->isValid() || CanonicalJson::encode($card) !== $json
            || $card->issuer_key_id !== $signed['issuer_key_id'] || $card->valid_until !== $signed['valid_until']
            || new DateTimeImmutable($signed['issued_at']) > $now || new DateTimeImmutable($card->valid_from) > $now
            || new DateTimeImmutable($card->valid_until) <= $now || ! in_array($card->entry->model, $allowedModels, true)) {
            throw new WireException(ErrorCode::Invalid);
        }
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
