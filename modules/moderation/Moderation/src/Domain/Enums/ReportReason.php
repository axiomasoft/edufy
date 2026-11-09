<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum ReportReason: string
{
    case Spam = 'spam';
    case Bullying = 'bullying';
    case Inappropriate = 'inappropriate';
    case Danger = 'danger';
    case Other = 'other';
}
