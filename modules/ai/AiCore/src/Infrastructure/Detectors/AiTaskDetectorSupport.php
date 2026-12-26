<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;

final class AiTaskDetectorSupport
{
    /** @var list<string> */
    public const array ACTIVE_STATUSES = [
        AiTaskStatus::Queued->value,
        AiTaskStatus::Running->value,
        AiTaskStatus::AwaitingConfirmation->value,
        AiTaskStatus::Confirmed->value,
    ];

    /** @var list<string> */
    public const array ATTESTED_STATUSES = [
        AiTaskStatus::Confirmed->value,
        AiTaskStatus::Completed->value,
    ];

    /** @var list<string> */
    public const array PRESCREEN_AGENT_CODES = [
        AgentCode::Moderation->value,
        AgentCode::Crisis->value,
    ];

    /** @var list<string> */
    public const array TERMINAL_FAILURE_STATUSES = [
        AiTaskStatus::Failed->value,
        AiTaskStatus::Cancelled->value,
        AiTaskStatus::Rejected->value,
    ];
}
