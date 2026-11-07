<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit;

use Carbon\CarbonImmutable;
use ContentStudio\Domain\Knowledge\Models\KbMaterialRightsRevision;
use PHPUnit\Framework\TestCase;

final class MaterialRightsExpiryTest extends TestCase
{
    public function test_effective_window_and_exact_expiry_boundary_semantics(): void
    {
        $effectiveFrom = CarbonImmutable::parse('2026-03-01T10:00:00Z');
        $expiresAt = CarbonImmutable::parse('2026-09-01T10:00:00Z');
        $originalId = '01920000-0000-7000-8000-0000000000aa';

        $revision = new KbMaterialRightsRevision([
            'source_revision' => 1,
            'original_id' => $originalId,
            'rights_revision' => 1,
            'effective_from' => $effectiveFrom,
            'expires_at' => $expiresAt,
            'indefinite_term_adjudicated' => false,
            'status' => 'active',
            'revoked_at' => null,
        ]);

        // 1 second before effective_from -> denied
        self::assertFalse($revision->isCurrentAt($effectiveFrom->subSecond(), 1, $originalId));
        // Exact effective_from -> allowed
        self::assertTrue($revision->isCurrentAt($effectiveFrom, 1, $originalId));
        // 1 second before expires_at -> allowed
        self::assertTrue($revision->isCurrentAt($expiresAt->subSecond(), 1, $originalId));
        // Exact expires_at instant -> expired (denied)
        self::assertFalse($revision->isCurrentAt($expiresAt, 1, $originalId));
        // After expires_at -> expired (denied)
        self::assertFalse($revision->isCurrentAt($expiresAt->addSecond(), 1, $originalId));
    }

    public function test_null_expires_at_requires_indefinite_term_adjudicated_and_revocation_blocks_immediately(): void
    {
        $effectiveFrom = CarbonImmutable::parse('2026-03-01T10:00:00Z');
        $originalId = '01920000-0000-7000-8000-0000000000aa';

        $unadjudicated = new KbMaterialRightsRevision([
            'source_revision' => 1,
            'original_id' => $originalId,
            'rights_revision' => 1,
            'effective_from' => $effectiveFrom,
            'expires_at' => null,
            'indefinite_term_adjudicated' => false,
            'status' => 'active',
            'revoked_at' => null,
        ]);
        self::assertFalse($unadjudicated->isCurrentAt($effectiveFrom->addDay(), 1, $originalId));

        $adjudicated = new KbMaterialRightsRevision([
            'source_revision' => 1,
            'original_id' => $originalId,
            'rights_revision' => 1,
            'effective_from' => $effectiveFrom,
            'expires_at' => null,
            'indefinite_term_adjudicated' => true,
            'status' => 'active',
            'revoked_at' => null,
        ]);
        self::assertTrue($adjudicated->isCurrentAt($effectiveFrom->addYears(5), 1, $originalId));

        $adjudicated->status = 'revoked';
        $adjudicated->revoked_at = $effectiveFrom->addDay();
        self::assertFalse($adjudicated->isCurrentAt($effectiveFrom->addDay(), 1, $originalId));
    }
}
