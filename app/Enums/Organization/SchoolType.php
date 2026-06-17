<?php

declare(strict_types=1);

namespace App\Enums\Organization;

/**
 * Тип учебного заведения. Определяет режим работы и применимость B2G/B2B-логики:
 * государственные школы привязаны к министерству, репетиторские центры — к платному режиму.
 */
enum SchoolType: string
{
    case Private = 'private';
    case State = 'state';
    case Center = 'center';
    case Online = 'online';
    case TutoringCenter = 'tutoring_center';
}
