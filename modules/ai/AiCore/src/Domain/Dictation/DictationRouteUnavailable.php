<?php

declare(strict_types=1);

namespace AiCore\Domain\Dictation;

use RuntimeException;

final class DictationRouteUnavailable extends RuntimeException
{
    public function __construct(public readonly string $route)
    {
        parent::__construct("Маршрут {$route} временно недоступен: целевая таблица отсутствует.");
    }
}
