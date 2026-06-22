<?php

declare(strict_types=1);

namespace App\Exceptions\Session;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Для предмета запроса не нашлась дисциплина в справочнике edu_disciplines. Старт сессии
 * невозможен: discipline_id у урока и ai-сессии — NOT NULL. Это конфигурационная брешь
 * (нет seed-дисциплины под subject), а не пользовательская ошибка, поэтому 422.
 */
final class DisciplineNotResolvedException extends HttpException
{
    public function __construct()
    {
        parent::__construct(
            statusCode: 422,
            message: 'Не удалось определить учебную дисциплину для выбранного предмета.',
        );
    }

    public function errorCode(): string
    {
        return 'DISCIPLINE_NOT_RESOLVED';
    }
}
