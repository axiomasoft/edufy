<?php

declare(strict_types=1);

namespace App\Support\Authorization;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Доменная ошибка API с машиночитаемым кодом. Несёт code/message, чтобы хендлер
 * исключений отдал единый конверт {error:{code,message}} вместо стандартного abort().
 * Так фронт всегда различает причину отказа (NOT_GUARDIAN, POLICY_VERSION_OUTDATED)
 * по стабильному коду, а не по тексту.
 */
final class ApiError extends HttpException
{
    public function __construct(
        int $statusCode,
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct(statusCode: $statusCode, message: $message);
    }
}
