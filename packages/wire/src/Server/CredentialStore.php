<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use Edufy\Wire\WireConfigurationError;
use SensitiveParameter;

/**
 * Owner-side registry of caller→owner service credentials: only sha256 hashes are configured (never plaintext), each with the
 * caller, slot (current|previous for bounded rotation) and an explicit operation allowlist. Lookup hashes the presented bearer and
 * compares against EVERY entry with hash_equals (no early exit). Entries marked testing are refused in production.
 */
final class CredentialStore
{
    /** @var list<array{caller: string, sha256: string, slot: string, operations: list<string>, testing: bool}> */
    private array $entries = [];

    /** @param list<array{caller: string, sha256: string, slot?: string, operations: list<string>, testing?: bool}> $entries */
    public function __construct(public readonly string $owner, array $entries, bool $production)
    {
        foreach ($entries as $e) {
            if (preg_match('/^[a-z][a-z0-9_]*$/D', $e['caller'] ?? '') !== 1 || $e['caller'] === $owner) {
                throw new WireConfigurationError('credential entry needs a foreign caller service name');
            }
            if (preg_match('/^[0-9a-f]{64}$/D', $e['sha256'] ?? '') !== 1) {
                throw new WireConfigurationError("credential of {$e['caller']}→{$owner} must be configured as a sha256 hex hash, not plaintext");
            }
            $slot = $e['slot'] ?? 'current';
            if (! in_array($slot, ['current', 'previous'], true)) {
                throw new WireConfigurationError('credential slot must be current or previous');
            }
            $testing = (bool) ($e['testing'] ?? false);
            if ($production && $testing) {
                throw new WireConfigurationError("testing credential of {$e['caller']}→{$owner} refused in production");
            }
            $this->entries[] = ['caller' => $e['caller'], 'sha256' => $e['sha256'], 'slot' => $slot, 'operations' => array_values($e['operations']), 'testing' => $testing];
        }
    }

    public function authenticate(#[SensitiveParameter] ?string $authorization): ?CallerIdentity
    {
        if ($authorization === null || ! str_starts_with($authorization, 'Bearer ')) {
            return null;
        }
        $token = substr($authorization, 7);
        if (strlen($token) < 32) {
            return null;
        }
        $presented = hash('sha256', $token);
        $match = null;
        foreach ($this->entries as $e) {
            if (hash_equals($e['sha256'], $presented) && $match === null) {
                $match = $e;
            }
        }

        return $match === null ? null : new CallerIdentity($match['caller'], $match['slot'], $match['operations']);
    }
}
