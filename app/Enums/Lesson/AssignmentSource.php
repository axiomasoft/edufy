<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Источник задания: учитель, родитель, фото страницы учебника (VLM-распознавание),
 * генерация ИИ или шаг платформенного курса.
 */
enum AssignmentSource: string
{
    case Teacher = 'teacher';
    case Parent = 'parent';
    case TextbookPhoto = 'textbook_photo';
    case AiGenerated = 'ai_generated';
    case CourseStep = 'course_step';
}
