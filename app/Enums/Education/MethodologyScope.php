<?php

declare(strict_types=1);

namespace App\Enums\Education;

/**
 * Область действия методики. Определяет, на каком уровне иерархии она применяется
 * и кто ей владеет: глобальная база, министерство, регион, конкретная школа или платформа.
 */
enum MethodologyScope: string
{
    case Global = 'global';
    case Ministry = 'ministry';
    case Regional = 'regional';
    case School = 'school';
    case Platform = 'platform';
}
