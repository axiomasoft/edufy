<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

use AzGuard\Roles\BaseRole;

final class SchoolAdminRole extends BaseRole
{
    /** Каталог permissions добавляют доменные волны; wildcard запрещён. */
    public function permissions(): array
    {
        return [
            'app.contingent.documents.read',
            'app.contingent.vetting.review',
            'app.contingent.transfer.manage',
            'app.contingent.transfer.complete',
            'app.contingent.transfer.notify',
            'app.ai.lesson.use',
            'app.vaulter.ai.use',
        ];
    }
}
