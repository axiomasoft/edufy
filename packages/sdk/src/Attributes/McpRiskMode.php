<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

/** Side-effect classification for tools exposed via MCP. */
enum McpRiskMode: string
{
    case ReadOnly = 'read_only';
    case IdempotentWrite = 'idempotent_write';
    case DestructiveWrite = 'destructive_write';
    case ExternalEffect = 'external_effect';
}
