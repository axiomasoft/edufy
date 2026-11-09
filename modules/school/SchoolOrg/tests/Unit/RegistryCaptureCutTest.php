<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Domain\Registry\RegistryCaptureCut;

final class RegistryCaptureCutTest extends TestCase
{
    private const string EPOCH = '01920000-0000-7000-8000-000000000001';

    public function test_cursor_preserves_uint64_precision_and_equality_includes_epoch(): void
    {
        $cut = new RegistryCaptureCut(self::EPOCH, '18446744073709551615');
        self::assertSame('18446744073709551615', $cut->cursor);
        self::assertTrue($cut->equals(new RegistryCaptureCut(self::EPOCH, $cut->cursor)));
        self::assertFalse($cut->equals(new RegistryCaptureCut(self::EPOCH, '0')));
        self::assertFalse($cut->equals(new RegistryCaptureCut('01920000-0000-7000-8000-000000000002', $cut->cursor)));
        self::assertSame(['epoch', 'cursor'], array_keys(get_object_vars($cut)));
    }

    #[DataProvider('invalidCuts')]
    public function test_invalid_or_noncanonical_cuts_are_rejected(string $epoch, string $cursor): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RegistryCaptureCut($epoch, $cursor);
    }

    public static function invalidCuts(): array
    {
        return [
            ['bad', '0'], ['01920000-ABCD-7000-8000-000000000001', '0'],
            [self::EPOCH, '-1'], [self::EPOCH, '01'], [self::EPOCH, '+1'], [self::EPOCH, '1.0'],
            [self::EPOCH, '1e2'], [self::EPOCH, ''], [self::EPOCH, "1\n"],
            [self::EPOCH, '18446744073709551616'], [self::EPOCH, '100000000000000000000'],
        ];
    }
}
