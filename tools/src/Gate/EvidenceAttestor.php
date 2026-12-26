<?php

declare(strict_types=1);

namespace EdufyTools\Gate;

use Edufy\Kernel\Json\JcsCanonicalizer;
use InvalidArgumentException;
use RuntimeException;

/**
 * Cryptographic evidence attestor (S16):
 * compiles canonical RFC 8785 JCS statements and signs/verifies DSSE v1.0 PAE envelopes with Ed25519.
 */
final class EvidenceAttestor
{
    public const string PAYLOAD_TYPE = 'application/vnd.in-toto+json';

    public const string STATEMENT_TYPE = 'https://in-toto.io/Statement/v1';

    /** @var list<string> */
    public const array REQUIRED_REVIEWER_ROLES = [
        'runtime_pg_ast',
        'security_oci_contracts',
        'architecture_constitution',
    ];

    /**
     * @param  array<string, mixed>  $predicate
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public static function buildStatement(string $subjectName, string $subjectSha256, string $predicateType, array $predicate): array
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $subjectSha256) !== 1) {
            throw new InvalidArgumentException('Subject SHA-256 digest must be 64 lowercase hex characters.');
        }

        return [
            '_type' => self::STATEMENT_TYPE,
            'subject' => [[
                'name' => $subjectName,
                'digest' => ['sha256' => $subjectSha256],
            ]],
            'predicateType' => $predicateType,
            'predicate' => $predicate,
        ];
    }

    #[\NoDiscard]
    public static function pae(string $payloadType, string $payload): string
    {
        return sprintf('DSSEv1 %d %s %d %s', strlen($payloadType), $payloadType, strlen($payload), $payload);
    }

    /**
     * @param  array<string, mixed>  $statement
     * @return array{payloadType: string, payload: string, signatures: list<array{keyid: string, sig: string}>}
     */
    #[\NoDiscard]
    public static function signEd25519(array $statement, string $keyId, string $sodiumSecretKey): array
    {
        if (! function_exists('sodium_crypto_sign_detached')) {
            throw new RuntimeException('ext-sodium is required for Ed25519 DSSE signing.');
        }
        if ($sodiumSecretKey === '') {
            throw new InvalidArgumentException('Ed25519 secret key must be non-empty.');
        }
        $payload = (new JcsCanonicalizer)->canonicalizeValue($statement);
        $pae = self::pae(self::PAYLOAD_TYPE, $payload);
        $sig = sodium_crypto_sign_detached($pae, $sodiumSecretKey);

        return [
            'payloadType' => self::PAYLOAD_TYPE,
            'payload' => base64_encode($payload),
            'signatures' => [[
                'keyid' => $keyId,
                'sig' => base64_encode($sig),
            ]],
        ];
    }

    /**
     * @param  array{payloadType: string, payload: string, signatures: list<array{keyid: string, sig: string}>}  $envelope
     * @param  array<string, string>  $trustedPublicKeys  keyid => raw sodium public key
     */
    #[\NoDiscard]
    public static function verifyEd25519(array $envelope, array $trustedPublicKeys): bool
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('ext-sodium is required for Ed25519 DSSE verification.');
        }
        $payload = base64_decode($envelope['payload'], true);
        if ($payload === false) {
            return false;
        }
        $pae = self::pae($envelope['payloadType'], $payload);

        foreach ($envelope['signatures'] as $entry) {
            $pub = $trustedPublicKeys[$entry['keyid']] ?? null;
            $sig = base64_decode($entry['sig'], true);
            if ($pub !== null && $pub !== '' && $sig !== false && $sig !== '' && sodium_crypto_sign_verify_detached($sig, $pae, $pub)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return list<string>
     */
    #[\NoDiscard]
    public static function validateTripleSignoff(array $bundle): array
    {
        $errors = [];
        $signoffs = is_array($bundle['signoffs'] ?? null) ? $bundle['signoffs'] : [];
        $seenSigners = [];
        foreach (self::REQUIRED_REVIEWER_ROLES as $role) {
            $entry = $signoffs[$role] ?? null;
            if (! is_array($entry) || ! is_string($entry['signer'] ?? null) || $entry['signer'] === '') {
                $errors[] = "Missing independent reviewer signoff for role '{$role}'.";

                continue;
            }
            $signer = $entry['signer'];
            if (isset($seenSigners[$signer])) {
                $errors[] = "Reviewer '{$signer}' signed multiple roles ('{$seenSigners[$signer]}' and '{$role}'); signoffs must be independent.";
            }
            $seenSigners[$signer] = $role;
        }

        return $errors;
    }
}
