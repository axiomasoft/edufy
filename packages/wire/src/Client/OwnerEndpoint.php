<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

use Edufy\Wire\WireConfigurationError;
use SensitiveParameter;

/**
 * Base URL + bearer service credential of ONE caller→owner pair (contracts/README.md: ≥32 bytes, per pair, secret env/store only).
 * Production refuses plain HTTP, short credentials and test/fake credentials; plaintext HTTP is allowed only with $testing=true.
 */
final readonly class OwnerEndpoint
{
    public function __construct(
        public string $caller,
        public string $owner,
        public string $baseUrl,
        #[SensitiveParameter] private string $credential,
        public bool $testing = false,
    ) {
        if (strlen($credential) < 32) {
            throw new WireConfigurationError("service credential {$caller}→{$owner} is shorter than 32 bytes");
        }
        if (! $testing) {
            if (! str_starts_with($baseUrl, 'https://')) {
                throw new WireConfigurationError("owner endpoint {$caller}→{$owner} must use https outside the explicit testing transport");
            }
            if (preg_match('/^(fake|test|dev|double|example|changeme)/i', $credential) === 1) {
                throw new WireConfigurationError("service credential {$caller}→{$owner} looks like a test/fake credential");
            }
        }
    }

    public function authorization(): string
    {
        return 'Bearer '.$this->credential;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['caller' => $this->caller, 'owner' => $this->owner, 'baseUrl' => $this->baseUrl, 'credential' => '[redacted]', 'testing' => $this->testing];
    }
}
