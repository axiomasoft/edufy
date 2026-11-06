<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit;

use ContentStudio\Application\Knowledge\Legal\KbSourceLegalPolicy;
use ContentStudio\Application\Knowledge\Legal\KbSourceLegalStateChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KbSourceRightsPolicyTest extends TestCase
{
    public static function rightsChanges(): array
    {
        return [
            'omitted retains license' => [[], true],
            'explicit null clears license' => [['license_basis' => null], false],
            'blank clears license' => [['license_basis' => "  \t"], false],
            'empty clears license' => [['license_basis' => ''], false],
            'invalid type cannot use old license' => [['license_basis' => []], false],
            'replacement license' => [['license_basis' => 'New license'], true],
            'change to public domain basis' => [['license_basis' => null, 'public_domain_basis' => 'Recorded PD basis'], true],
        ];
    }

    #[DataProvider('rightsChanges')]
    public function test_approval_checks_the_basis_that_will_remain_after_the_transition(array $changes, bool $allowed): void
    {
        $snapshot = ['source_type' => 'modern_textbook', 'license_basis' => 'Existing license', 'public_domain_basis' => null];
        $payload = $changes + ['legal_reviewed_by' => 'Named review fixture',
            'legal_reviewed_at' => '2026-11-05T00:00:00Z', 'legal_review_notes' => 'Review fixture'];
        self::assertSame($allowed, (new KbSourceLegalPolicy)->approve('actor', $snapshot, $payload));
        if ($allowed) {
            $stored = array_replace($snapshot, (new KbSourceLegalStateChanges)->apply('approved', $payload));
            self::assertTrue(is_string($stored['license_basis']) && trim($stored['license_basis']) !== ''
                || is_string($stored['public_domain_basis']) && trim($stored['public_domain_basis']) !== '');
        }
    }

    public function test_omitted_basis_is_absent_from_changes_but_explicit_clear_is_retained(): void
    {
        $payload = ['legal_reviewed_by' => 'Named review fixture',
            'legal_reviewed_at' => '2026-11-05T00:00:00Z', 'legal_review_notes' => 'Review fixture'];
        $changes = new KbSourceLegalStateChanges;
        self::assertArrayNotHasKey('license_basis', $changes->apply('approved', $payload));
        self::assertArrayNotHasKey('public_domain_basis', $changes->apply('approved', $payload));
        self::assertNull($changes->apply('approved', $payload + ['license_basis' => null])['license_basis']);
    }
}
