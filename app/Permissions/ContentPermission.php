<?php

declare(strict_types=1);

namespace App\Permissions;

use AzGuard\Attributes\RoleOnly;
use AzGuard\Permissions\InteractsWithPanel;

/**
 * Право управления учебным контентом (дисциплины, методики, материалы, программы, оцифровка) —
 * министерство/админ.
 */
enum ContentPermission: string
{
    use InteractsWithPanel;

    #[RoleOnly]
    case Manage = 'content.manage';
}
