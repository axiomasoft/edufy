<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeMcp
{
    public const string TOOL_NAME_PATTERN = '/^[a-z][a-z0-9_]{1,31}(\.[a-z][a-z0-9_]{1,47}){1,3}$/D';

    /** @var list<string> */
    public const array ALLOWED_RISK_MODES = ['read_only', 'idempotent_write', 'destructive_write', 'external_effect'];

    public function __construct(
        public string $name,
        public string $description,
        public string $riskMode = 'read_only',
    ) {
        if (preg_match(self::TOOL_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('ExposeMcp name "%s" must be lowercase dotted snake_case.', $name));
        }
        if (trim($description) === '') {
            throw new InvalidArgumentException(sprintf('ExposeMcp tool "%s" requires a non-empty description.', $name));
        }
        if (! in_array($riskMode, self::ALLOWED_RISK_MODES, true)) {
            throw new InvalidArgumentException(sprintf('ExposeMcp riskMode "%s" is invalid.', $riskMode));
        }
    }
}
