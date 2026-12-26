<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Edufy\Runtime\CapabilityUnavailable;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Enums\Cas\ScanVerdict;

final class DeterministicTestScanner implements ContentScanner
{
    private bool $unavailable = false;

    public function __construct()
    {
        FakeProviderGuard::assertAllowed();
    }

    public function key(): string
    {
        return 'deterministic-test';
    }

    public function version(): string
    {
        return '1';
    }

    public function simulateUnavailable(bool $unavailable = true): void
    {
        $this->unavailable = $unavailable;
    }

    public function scan(ScanInput $input): ScanResult
    {
        FakeProviderGuard::assertAllowed();
        $bytes = $this->unavailable ? false : stream_get_contents($input->stream);
        if ($bytes === false || strlen($bytes) !== $input->size) {
            return new ScanResult(ScanVerdict::Failed, 'scanner_unavailable', true);
        }

        return new ScanResult(str_contains($bytes, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE') ? ScanVerdict::Infected : ScanVerdict::Clean);
    }
}

/** Files does not load the AI service's provider guard. */
final class FakeProviderGuard
{
    public static function assertAllowed(): void
    {
        if (app()->environment('production')) {
            throw new CapabilityUnavailable('files.content_scanner', 'files', 'production_fake_forbidden');
        }
    }
}
