<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Contracts\ReportingCaptureCut;

final class ReportingCaptureCutTest extends TestCase
{
    public function test_public_cut_preserves_uint64_precision_and_requires_the_same_epoch(): void
    {
        $epoch = '01920000-0000-7000-8000-000000000001';
        $cut = new ReportingCaptureCut($epoch, '18446744073709551615');
        self::assertSame('18446744073709551615', $cut->cursor);
        self::assertTrue($cut->equals(new ReportingCaptureCut($epoch, $cut->cursor)));
        self::assertFalse($cut->equals(new ReportingCaptureCut($epoch, '0')));
        self::assertFalse($cut->equals(new ReportingCaptureCut('01920000-0000-7000-8000-000000000002', $cut->cursor)));
        self::assertSame(['epoch', 'cursor'], array_keys(get_object_vars($cut)));
    }

    #[DataProvider('invalidCuts')]
    public function test_noncanonical_or_out_of_range_cuts_are_denied(string $epoch, string $cursor): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReportingCaptureCut($epoch, $cursor);
    }

    public static function invalidCuts(): array
    {
        $epoch = '01920000-0000-7000-8000-000000000001';

        return [['bad', '0'], ['01920000-ABCD-7000-8000-000000000001', '0'],
            [$epoch, '-1'], [$epoch, '01'], [$epoch, '+1'], [$epoch, '1.0'], [$epoch, '1e2'],
            [$epoch, ''], [$epoch, "1\n"], [$epoch, '18446744073709551616'], [$epoch, '100000000000000000000']];
    }
}
