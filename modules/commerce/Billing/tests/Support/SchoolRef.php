<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Illuminate\Support\Str;

/**
 * C4.1: a school is school/SchoolOrg-owned (another service); Billing keeps only its id and the holder morph value it
 * always stored for school accounts. Test stand-in for SchoolOrg\Domain\Models\School: no foreign model, no table.
 */
final readonly class SchoolRef
{
    /** Holder type of school credit accounts (EntitlementRepository::SCHOOL_HOLDER_TYPES). */
    public const MORPH = 'SchoolOrg\\Domain\\Models\\School';

    public function __construct(public string $id) {}

    /** A school known to the platform: its effective billing policy snapshot is in place (BillingPolicy::forSchool). */
    public static function create(): self
    {
        $school = new self((string) Str::uuid7());
        BillingPolicy::forSchool($school->id);

        return $school;
    }

    public function getMorphClass(): string
    {
        return self::MORPH;
    }
}
