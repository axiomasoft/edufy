<?php

declare(strict_types=1);

namespace App\Dto\Actions\Session;

/**
 * Команда старта ИИ-сессии: ученик, для которого стартуем. subject в MVP не влияет на
 * создаваемые записи (discipline_id остаётся NULL), но валидируется на входе как маркер
 * будущей привязки к дисциплине.
 */
final readonly class StartSessionCommand
{
    public function __construct(
        public string $studentId,
        public string $subject,
    ) {}
}
