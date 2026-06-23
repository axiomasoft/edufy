<?php

declare(strict_types=1);

namespace App\Exceptions\Lesson;

use App\Enums\Lesson\LessonStatus;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Недопустимый переход по графу жизненного цикла урока (LessonStatus): например, попытка
 * отменить уже завершённый/пропущенный/отменённый урок. 422 с кодом LESSON_TRANSITION_NOT_ALLOWED —
 * клиент понимает, что урок в неподходящем статусе, и не ретраит вслепую.
 */
final class LessonTransitionNotAllowedException extends HttpException
{
    public function __construct(LessonStatus $from, LessonStatus $to)
    {
        parent::__construct(
            statusCode: 422,
            message: "Урок в статусе «{$from->value}» нельзя перевести в «{$to->value}».",
        );
    }

    public function errorCode(): string
    {
        return 'LESSON_TRANSITION_NOT_ALLOWED';
    }
}
