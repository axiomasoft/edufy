<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Тип записи урока: видео (экран/доска) или аудио. Видео лица на сервер не пишется (edge-AI).
 */
enum LessonMediaType: string
{
    case Video = 'video';
    case Audio = 'audio';
}
