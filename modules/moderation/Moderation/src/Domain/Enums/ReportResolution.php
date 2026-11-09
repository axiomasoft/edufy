<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum ReportResolution: string
{
    case None = 'none';
    case ContentHidden = 'content_hidden';
    case Warning = 'warning';
    case Sanction = 'sanction';
    case Escalated = 'escalated';
}
