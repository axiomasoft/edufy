<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

final class AiTaskDetectorSupport
{
    /** @var list<string> */
    public const ACTIVE_STATUSES = ['queued', 'running', 'awaiting_confirmation', 'confirmed'];

    /** @var list<string> */
    public const ATTESTED_STATUSES = ['confirmed', 'completed'];

    /** @var list<string> */
    public const PRESCREEN_AGENT_CODES = ['moderation', 'crisis'];

    /** @var list<string> */
    public const TERMINAL_FAILURE_STATUSES = ['failed', 'cancelled', 'rejected'];
}
