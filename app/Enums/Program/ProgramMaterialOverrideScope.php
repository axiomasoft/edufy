<?php

declare(strict_types=1);

namespace App\Enums\Program;

/**
 * Уровень, на котором материал программы переопределяет глобальную область видимости:
 * региональный или школьный.
 */
enum ProgramMaterialOverrideScope: string
{
    case Regional = 'regional';
    case School = 'school';
}
