<?php

declare(strict_types=1);

namespace App\Exceptions\Session;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * У ученика уже есть активная ИИ-сессия. Параллельные сессии запрещены: одна камера,
 * один контекст внимания. 409 с кодом SESSION_ALREADY_ACTIVE — клиент должен закрыть старую.
 */
final class SessionAlreadyActiveException extends HttpException
{
    public function __construct()
    {
        parent::__construct(
            statusCode: 409,
            message: 'У ученика уже есть активная ИИ-сессия.',
        );
    }

    public function errorCode(): string
    {
        return 'SESSION_ALREADY_ACTIVE';
    }
}
