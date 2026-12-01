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
            'app.admin.billing.read',
            'app.admin.billing.manage',
            'app.admin.tariffs.read',
            'app.admin.tariffs.manage',
            'app.admin.ai.read',
            'app.admin.ai.reconcile',
            'app.admin.documents.read',
            'app.admin.documents.manage',
            'app.admin.storefront.manage',
            'app.admin.moderation.manage',
            'app.admin.crm.read',
            'app.admin.crm.manage',
        ];
    }
}
