<?php

declare(strict_types=1);

namespace Government\Infrastructure\Authorization;

use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Scopes\AssignmentScopePolicy;
use Government\Domain\Authorization\AccountSubject;
use Government\Domain\Authorization\MinistryOfficialRole;
use Government\Domain\Models\Ministry;

/** Gov panel. Grants are the local ministry membership rule, not an Identity role. */
final class MinistryPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'gov';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel
            ->for(AccountSubject::class)
            ->default()
            ->permissions([app(MinistryGrantSource::class)])
            ->roles([MinistryOfficialRole::class])
            ->scopes(AssignmentScopePolicy::inherit(Ministry::class));
    }
}
