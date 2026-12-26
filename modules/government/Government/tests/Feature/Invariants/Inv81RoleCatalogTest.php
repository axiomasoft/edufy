<?php

declare(strict_types=1);

use Government\Domain\Authorization\GovPermission;
use Government\Domain\Authorization\GovPermissionCatalog;
use Government\Domain\Authorization\MinistryOfficialRole;

uses()->group('GovernmentInvariants');

describe('GovernmentInvariants inv 81', function (): void {
    it('catalog allows only gov view keys and exports.generate', function (): void {
        foreach (GovPermissionCatalog::keys() as $key) {
            expect(GovPermissionCatalog::isAllowedKey(key: $key))->toBeTrue();
        }

        $role = new MinistryOfficialRole;
        foreach ($role->permissions() as $permission) {
            $key = 'gov.'.$permission->value;
            expect($key)->toMatch('/^gov(\.[a-z0-9_]+)+\.view$|^gov\.exports\.generate$/')
                ->and(GovPermissionCatalog::isAllowedKey(key: $key))->toBeTrue();
        }
    });

    it('detector rejects mutation keys outside the catalog', function (): void {
        expect(GovPermissionCatalog::isAllowedKey(key: 'gov.schools.update'))->toBeFalse()
            ->and(GovPermissionCatalog::isAllowedKey(key: 'gov.admin.delete'))->toBeFalse();
    });

    it('negative ritual: a forged gov permission key fails the catalog predicate', function (): void {
        $forged = 'gov.'.GovPermission::SchoolsDashboardView->value.'.mutate';

        expect(GovPermissionCatalog::isAllowedKey(key: $forged))->toBeFalse();
    });
});
