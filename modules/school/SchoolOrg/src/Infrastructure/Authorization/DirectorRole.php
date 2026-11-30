<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;

final class DirectorRole extends BaseRole
{
    /** Каталог permissions добавляют доменные волны; wildcard запрещён. */
    public function permissions(): array
    {
        return ['app.contingent.documents.read', 'app.contingent.vetting.review', 'app.ai.lesson.use', 'app.vaulter.ai.use'];
    }
}
