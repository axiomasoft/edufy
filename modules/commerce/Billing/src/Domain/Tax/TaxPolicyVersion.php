<?php

declare(strict_types=1);

namespace Billing\Domain\Tax;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

enum TaxPolicyVersion: string
{
    case Vat20 = 'ru-tax-2019';
    case Vat22 = 'ru-tax-2026';

    public static function at(DateTimeInterface $taxPoint): self
    {
        $utcTaxPoint = DateTimeImmutable::createFromInterface($taxPoint)->setTimezone(new DateTimeZone('UTC'));

        return $utcTaxPoint->format('Y-m-d') >= '2026-01-01' ? self::Vat22 : self::Vat20;
    }

    public function effectiveFrom(): string
    {
        return match ($this) {
            self::Vat20 => '2019-01-01',
            self::Vat22 => '2026-01-01',
        };
    }

    public function standardRate(): int
    {
        return match ($this) {
            self::Vat20 => 2000,
            self::Vat22 => 2200,
        };
    }
}
