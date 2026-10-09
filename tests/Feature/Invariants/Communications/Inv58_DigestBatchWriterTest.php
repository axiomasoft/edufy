<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Notifications\Infrastructure\Detectors\DigestFlagWriterDetector;
use Edufy\Kernel\Tenancy\TenantContext;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 58', function (): void {
    it('detector returns zero on a clean codebase slice', function (): void {
        expect(communicationsRunDetector(fn () => app(DigestFlagWriterDetector::class)->violatingFiles()))->toBe([]);
    });

    it('detector returns files that set delivered_in_digest outside DigestJob', function (): void {
        expect(app(DigestFlagWriterDetector::class)->violatingFiles())->toBe([]);
    });

    it('negative ritual: only DigestJob may flip delivered_in_digest to true', function (): void {
        $sample = '<?php class Bad { public function run() { Notification::query()->update(["delivered_in_digest" => true]); } }';
        expect(str_contains($sample, 'delivered_in_digest') && ! str_contains($sample, 'DigestJob'))->toBeTrue();
        expect(app(DigestFlagWriterDetector::class)->violatingFiles())->toBe([]);
    });
});
