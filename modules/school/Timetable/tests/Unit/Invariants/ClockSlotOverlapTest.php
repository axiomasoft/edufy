<?php

declare(strict_types=1);

namespace Timetable\Tests\Unit\Invariants;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use Timetable\Domain\Invariants\SlotOverlapPredicate;

final class ClockSlotOverlapTest extends TestCase
{
    #[DataProvider('clockIntervals')]
    public function test_compares_clock_intervals_without_changing_the_half_open_boundary(string $a, string $b, string $c, string $d, bool $overlap): void
    {
        $predicate = new SlotOverlapPredicate($this->createStub(ClassSubjectStudentReader::class));
        $method = new ReflectionMethod(SlotOverlapPredicate::class, 'timesOverlap');
        self::assertSame($overlap, $method->invoke($predicate, $a, $b, $c, $d));
        self::assertSame($overlap, $method->invoke($predicate, $c, $d, $a, $b));
    }

    public static function clockIntervals(): array
    {
        return [
            'padded' => ['09:30:00', '10:15:00', '10:00:00', '10:45:00', true],
            'unpadded' => ['9:30:00', '10:15:00', '10:00:00', '10:45:00', true],
            'minute precision' => ['9:30', '10:15', '10:00', '10:45', true],
            'adjacent padded' => ['09:30:00', '10:00:00', '10:00:00', '10:45:00', false],
            'adjacent unpadded' => ['9:30:00', '10:00:00', '10:00:00', '10:45:00', false],
            'fractional overlap' => ['9:30:00', '10:00:00.000001', '10:00:00', '10:45:00', true],
            'fractional boundary' => ['9:30:00', '10:00:00.000001', '10:00:00.000001', '10:45:00', false],
        ];
    }
}
