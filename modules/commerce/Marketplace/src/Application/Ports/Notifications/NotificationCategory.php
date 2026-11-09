<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/NotificationCategory (owner: notifications); owner protocol integration pending. */
enum NotificationCategory: string
{
    case Grades = 'grades';
    case Homework = 'homework';
    case Attendance = 'attendance';
    case Behavior = 'behavior';
    case Messages = 'messages';
    case Social = 'social';
    case Billing = 'billing';
    case AiSummaries = 'ai_summaries';
    case Crisis = 'crisis';
    case Enrollment = 'enrollment';
    case Schedule = 'schedule';
    case Moderation = 'moderation';
}
