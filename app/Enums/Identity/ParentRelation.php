<?php

declare(strict_types=1);

namespace App\Enums\Identity;

/**
 * Тип связи взрослого с учеником: родитель, опекун или иное.
 */
enum ParentRelation: string
{
    case Parent = 'parent';
    case Guardian = 'guardian';
    case Other = 'other';
}
