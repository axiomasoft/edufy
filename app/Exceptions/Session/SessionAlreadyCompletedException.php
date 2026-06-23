<?php

declare(strict_types=1);

namespace App\Exceptions\Session;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Сессия уже завершена — повторный end не делает второго FSM-перехода и не диспатчит
 * второй отчётный Job (идемпотентность). 409 с кодом SESSION_ALREADY_COMPLETED: клиент
 * понимает, что операция уже выполнена ранее, и не считает это новой ошибкой.
 */
final class SessionAlreadyCompletedException extends HttpException
{
    public function __construct()
    {
        parent::__construct(
            statusCode: 409,
            message: 'ИИ-сессия уже завершена.',
        );
    }

    public function errorCode(): string
    {
        return 'SESSION_ALREADY_COMPLETED';
    }
}
