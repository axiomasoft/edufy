<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Тип высокочастотного события урока в потоке телеметрии (lsn_events): обновление
 * внимания, снимок тетради, выданная подсказка, верный/неверный ответ.
 */
enum LessonEventType: string
{
    case AttentionUpdate = 'attention_update';
    case ScreenshotTaken = 'screenshot_taken';
    case HintGiven = 'hint_given';
    case AnswerCorrect = 'answer_correct';
    case AnswerWrong = 'answer_wrong';
}
