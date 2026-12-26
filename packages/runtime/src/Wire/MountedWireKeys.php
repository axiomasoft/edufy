<?php

declare(strict_types=1);

namespace Edufy\Runtime\Wire;

use Edufy\Wire\Security\KeyRingInterface;
use RuntimeException;

/**
 * Loads Wire HMAC keys from a mounted read-only secret directory (S10/S11).
 */
final readonly class MountedWireKeys implements KeyRingInterface
{
    /** @param array<string, string> $keys */
    private function __construct(
        private string $activeKeyId,
        private array $keys,
    ) {}

    public static function fromDirectory(string $directory): self
    {
        $indexPath = rtrim($directory, '/').'/keyring.json';
        if (! is_file($indexPath)) {
            throw new RuntimeException(sprintf('Wire keyring file missing: "%s".', $indexPath));
        }
        $raw = file_get_contents($indexPath);
        if ($raw === false) {
            throw new RuntimeException(sprintf('Cannot read Wire keyring file: "%s".', $indexPath));
        }
        $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_string($data['active_key_id'] ?? null) || ! is_array($data['keys'] ?? null)) {
            throw new RuntimeException('Malformed Wire keyring.json structure.');
        }

        $keys = [];
        foreach ($data['keys'] as $kid => $secret) {
            if (! is_string($kid) || ! is_string($secret) || strlen($secret) < 32) {
                throw new RuntimeException(sprintf('Invalid Wire key entry "%s".', (string) $kid));
            }
            $keys[$kid] = $secret;
        }
        if (! isset($keys[$data['active_key_id']])) {
            throw new RuntimeException('Active Wire key id not present in keyring.');
        }

        return new self($data['active_key_id'], $keys);
    }

    public function activeKeyId(): string
    {
        return $this->activeKeyId;
    }

    public function secretFor(string $keyId): ?string
    {
        return $this->keys[$keyId] ?? null;
    }
}
