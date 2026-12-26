<?php

declare(strict_types=1);

namespace Edufy\Kernel\Money;

use InvalidArgumentException;

/**
 * Exact integer minor-unit money value object (zero floating point).
 */
final readonly class MoneyAmount
{
    /** @var array<string, int> */
    private const array CURRENCY_SCALES = [
        'RUB' => 2,
        'USD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'KZT' => 2,
        'BYN' => 2,
        'JPY' => 0,
        'BHD' => 3,
    ];

    public string $currency;

    public function __construct(
        public int $minorUnits,
        string $currency,
    ) {
        $normalized = strtoupper($currency);
        if (preg_match('/^[A-Z]{3}$/D', $normalized) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ISO-4217 currency code "%s".', $currency));
        }
        $this->currency = $normalized;
    }

    public static function fromDecimalString(string $decimal, string $currency): self
    {
        $normalized = strtoupper($currency);
        $scale = self::CURRENCY_SCALES[$normalized] ?? 2;
        if (preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', $decimal, $m) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid decimal amount "%s".', $decimal));
        }
        $sign = $m[1] === '-' ? -1 : 1;
        $whole = $m[2];
        $frac = $m[3] ?? '';
        if (strlen($frac) > $scale) {
            throw new InvalidArgumentException(sprintf('Amount "%s" exceeds scale %d for %s.', $decimal, $scale, $normalized));
        }
        $minor = (int) ($whole.str_pad($frac, $scale, '0'));

        return new self($sign * $minor, $normalized);
    }

    #[\NoDiscard]
    public function add(self $other): self
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException('Cannot add MoneyAmount with different currencies.');
        }

        return new self($this->minorUnits + $other->minorUnits, $this->currency);
    }

    #[\NoDiscard]
    public function toDecimalString(): string
    {
        $scale = self::CURRENCY_SCALES[$this->currency] ?? 2;
        $sign = $this->minorUnits < 0 ? '-' : '';
        $abs = abs($this->minorUnits);
        if ($scale === 0) {
            return $sign.(string) $abs;
        }
        $factor = 10 ** $scale;

        return $sign.intdiv($abs, $factor).'.'.str_pad((string) ($abs % $factor), $scale, '0', STR_PAD_LEFT);
    }
}
