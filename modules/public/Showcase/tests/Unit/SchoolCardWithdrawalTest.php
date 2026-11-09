<?php

declare(strict_types=1);

namespace Showcase\Tests\Unit;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Showcase\Tests\Support\SyntheticPublicSchoolCardOwnerWitness;

final class SchoolCardWithdrawalTest extends TestCase
{
    #[Test]
    public function synthetic_owner_witness_returns_tombstone_without_fields_when_withdrawn(): void
    {
        $witness = new SyntheticPublicSchoolCardOwnerWitness();
        $witness->putWithdrawnCard('school-1', 'ref-1', 2);

        $reply = $witness->read('school-1', 'ref-1', 1, 'op-1');
        self::assertSame(2, $reply['revision']);
        self::assertSame('withdrawn', $reply['data']['state']);
        self::assertArrayNotHasKey('fields', $reply['data']);
    }

    #[Test]
    public function synthetic_owner_witness_rejects_wrong_caller_or_cross_school(): void
    {
        $witness = new SyntheticPublicSchoolCardOwnerWitness();
        $witness->putPublishedCard('school-1', 'ref-1', 1, 'School 1', CarbonImmutable::parse('2026-11-07T12:05:00Z'));

        $this->expectException(InvalidArgumentException::class);
        $witness->read('school-2', 'ref-1', 1, 'op-1');
    }
}
