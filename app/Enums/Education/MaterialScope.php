<?php

declare(strict_types=1);

namespace App\Enums\Education;

/**
 * Область видимости материала. Глобальные материалы доступны везде, регион/школа/платформа
 * сужают видимость. В отличие от методик, у материалов нет уровня ministry.
 */
enum MaterialScope: string
{
    case Global = 'global';
    case Regional = 'regional';
    case School = 'school';
    case Platform = 'platform';
}
