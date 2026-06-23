<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Тип высокочастотного события урока в потоке телеметрии (lsn_events): обновление
 * внимания, снимок тетради, выданная подсказка, верный/неверный ответ. Сюда же кладём
 * редкие lifecycle-маркеры (отмена урока, авто-пропуск по таймауту) — append-only лента
 * остаётся единым журналом того, что происходило с уроком.
 */
enum LessonEventType: string
{
    case AttentionUpdate = 'attention_update';
    case ScreenshotTaken = 'screenshot_taken';
    case HintGiven = 'hint_given';
    case AnswerCorrect = 'answer_correct';
    case AnswerWrong = 'answer_wrong';
    case LessonCancelled = 'lesson_cancelled';
    case LessonMissed = 'lesson_missed';
    case LessonInterrupted = 'lesson_interrupted';
}
