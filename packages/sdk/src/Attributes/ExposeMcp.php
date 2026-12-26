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

    public McpRiskMode $riskMode;

    public function __construct(
        public string $name,
        public string $description,
        McpRiskMode|string $riskMode = McpRiskMode::ReadOnly,
    ) {
        if (preg_match(self::TOOL_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('ExposeMcp name "%s" must be lowercase dotted snake_case.', $name));
        }
        if (trim($description) === '') {
            throw new InvalidArgumentException(sprintf('ExposeMcp tool "%s" requires a non-empty description.', $name));
        }
        $resolved = $riskMode instanceof McpRiskMode ? $riskMode : McpRiskMode::tryFrom($riskMode);
        if ($resolved === null) {
            throw new InvalidArgumentException(sprintf('ExposeMcp riskMode "%s" is invalid.', $riskMode));
        }
        $this->riskMode = $resolved;
    }
}
