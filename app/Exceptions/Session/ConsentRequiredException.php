<?php

declare(strict_types=1);

namespace App\Exceptions\Session;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Нет действующего согласия pd_processing — старт ИИ-сессии запрещён (ФЗ-152).
 * 403 с машинным кодом CONSENT_REQUIRED, чтобы клиент отвёл родителя на экран согласия.
 */
final class ConsentRequiredException extends HttpException
{
    public function __construct()
    {
        parent::__construct(
            statusCode: 403,
            message: 'Для старта ИИ-сессии требуется действующее согласие на обработку персональных данных.',
        );
    }

    public function errorCode(): string
    {
        return 'CONSENT_REQUIRED';
    }
}
