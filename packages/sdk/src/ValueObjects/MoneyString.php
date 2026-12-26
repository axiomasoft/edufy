<?php

declare(strict_types=1);

namespace Edufy\Sdk\ValueObjects;

use InvalidArgumentException;

final readonly class MoneyString
{
    private const string AMOUNT_PATTERN = '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]{1,8})?$/D';

    private const string CURRENCY_PATTERN = '/^[A-Z]{3}$/D';

    public function __construct(
        public string $amount,
        public string $currency,
    ) {
        if (preg_match(self::AMOUNT_PATTERN, $amount) !== 1) {
            throw new InvalidArgumentException(sprintf('MoneyString amount "%s" must be an exact decimal string.', $amount));
        }
        if (preg_match(self::CURRENCY_PATTERN, $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('MoneyString currency "%s" must be an ISO-4217 3-letter uppercase code.', $currency));
        }
    }

    public function __toString(): string
    {
        return $this->amount.' '.$this->currency;
    }
}
