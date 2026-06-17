<?php

declare(strict_types=1);

namespace App\Enums\Program;

/**
 * Тип сущности, к которой применяется явное переопределение в региональной программе.
 * Дискриминатор для полиморфной ссылки entity_id в prg_overrides.
 */
enum OverrideEntityType: string
{
    case Discipline = 'discipline';
    case Material = 'material';
    case Methodology = 'methodology';
}
