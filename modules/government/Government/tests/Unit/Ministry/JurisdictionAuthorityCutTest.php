<?php

declare(strict_types=1);

namespace Government\Tests\Unit\Ministry;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JurisdictionAuthorityCutTest extends TestCase
{
    private const string EPOCH = '01920000-0000-7000-8000-000000000001';

    public function test_uint64_cursors_remain_exact_strings_and_equality_requires_the_epoch(): void
    {
        foreach (['0', '9', '10', '9223372036854775808', '18446744073709551615'] as $cursor) {
            $cut = new JurisdictionAuthorityCut(self::EPOCH, $cursor);
            self::assertSame($cursor, $cut->cursor);
            self::assertTrue($cut->equals(new JurisdictionAuthorityCut(self::EPOCH, $cursor)));
            self::assertFalse($cut->equals(new JurisdictionAuthorityCut('01920000-0000-7000-8000-000000000002', $cursor)));
            self::assertSame(['epoch', 'cursor'], array_keys(get_object_vars($cut)));
        }
        self::assertFalse((new JurisdictionAuthorityCut(self::EPOCH, '9'))->equals(new JurisdictionAuthorityCut(self::EPOCH, '10')));
    }

    #[DataProvider('invalidCuts')]
    public function test_invalid_or_lossy_cut_encodings_are_refused(string $epoch, string $cursor): void
    {
        $this->expectException(InvalidArgumentException::class);
        new JurisdictionAuthorityCut($epoch, $cursor);
    }

    public static function invalidCuts(): array
    {
        return array_map(static fn (string $cursor): array => [self::EPOCH, $cursor],
            ['', '-1', '+1', '01', '1.0', '1e2', ' 1', '1\n', '18446744073709551616', '100000000000000000000'])
            + ['missing epoch' => ['', '0'], 'non UUID epoch' => ['government', '0'],
                'noncanonical epoch' => ['01920000-0000-7000-8000-00000000000A', '0']];
    }
}
