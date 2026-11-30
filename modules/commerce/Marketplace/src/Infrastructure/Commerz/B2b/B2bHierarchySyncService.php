<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\B2b;

use Commerz\B2b\Approvals\Contracts\ApprovalFlows;
use Commerz\B2b\Approvals\Data\CreateApprovalRule;
use Commerz\B2b\BusinessUnits\Contracts\BusinessUnits;
use Commerz\B2b\BusinessUnits\Data\AssignAssociate;
use Commerz\B2b\BusinessUnits\Data\BusinessUnitId;
use Commerz\B2b\BusinessUnits\Data\BusinessUnitView;
use Commerz\B2b\BusinessUnits\Data\CreateBusinessUnit;
use Commerz\B2b\BusinessUnits\Data\RemoveAssociate;
use Commerz\B2b\BusinessUnits\Data\UpdateBusinessUnit;
use Commerz\B2b\BusinessUnits\Enums\AssociateRole;
use Commerz\Identity\CustomerRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class B2bHierarchySyncService
{
    private const string APPROVAL_RULE = 'Edufy ministry approval';

    public function __construct(private BusinessUnits $units, private ApprovalFlows $approvals) {}

    /**
     * Mirrors a school path supplied by the organization owners, with their complete role rosters.
     *
     * @param array{id: string, name: string} $ministry
     * @param array{id: string, name: string, ministry_id: string} $region
     * @param array{id: string, name: string, ministry_id: string, region_id: string} $school
     * @param list<string> $directors
     * @param list<string> $ministryOfficials
     */
    public function sync(array $ministry, array $region, array $school, array $directors, array $ministryOfficials): BusinessUnitView
    {
        if ($region['ministry_id'] !== $ministry['id'] || $school['ministry_id'] !== $ministry['id']
            || $school['region_id'] !== $region['id']) {
            throw new InvalidArgumentException('Organization path is inconsistent.');
        }
        foreach ([$ministry['id'], $region['id'], $school['id'], ...$directors, ...$ministryOfficials] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Organization and account identifiers must be UUIDs.');
            }
        }

        return DB::transaction(function () use ($ministry, $region, $school, $directors, $ministryOfficials): BusinessUnitView {
            $ministryCode = 'ministry_'.strtolower($ministry['id']);
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerce.b2b.'.$ministryCode]);

            $root = $this->syncUnit($ministryCode, $ministry['name'], null);
            $branch = $this->syncUnit('region_'.strtolower($region['id']), $region['name'], $root->id);
            $unit = $this->syncUnit('school_'.strtolower($school['id']), $school['name'], $branch->id);
            $this->syncAssociates($root->id, AssociateRole::Approver, $ministryOfficials);
            $this->syncAssociates($unit->id, AssociateRole::Buyer, $directors);

            foreach ($this->approvals->rulesFor($root->id, includeInherited: false) as $rule) {
                if ($rule->name === self::APPROVAL_RULE) {
                    return $unit;
                }
            }

            $this->approvals->createRule(new CreateApprovalRule(
                $root->id, self::APPROVAL_RULE, Money::ofMinor(0, $root->defaultCurrency),
            ));

            return $unit;
        });
    }

    private function syncUnit(string $code, string $name, ?BusinessUnitId $parent): BusinessUnitView
    {
        $unit = $this->units->findByCode($code);
        if ($unit === null) {
            return $this->units->create(new CreateBusinessUnit($code, $name, Currency::of('RUB'), $parent));
        }
        if ($unit->parentId?->value !== $parent?->value || $unit->depth > 10) {
            throw new LogicException('Existing business unit has a different organization path.');
        }

        return $unit->name === $name ? $unit : $this->units->update(new UpdateBusinessUnit($unit->id, name: $name));
    }

    /** @param list<string> $accountIds */
    private function syncAssociates(BusinessUnitId $unit, AssociateRole $role, array $accountIds): void
    {
        $desired = [];
        foreach ($accountIds as $id) {
            $customer = CustomerRef::of('edufy', strtolower($id));
            $desired[(string) $customer] = $customer;
        }
        foreach ($this->units->associates($unit, includeInherited: false) as $current) {
            $key = (string) $current->customer;
            if ($current->role === $role && $current->customer->type === 'edufy') {
                if (isset($desired[$key])) {
                    unset($desired[$key]);
                } else {
                    $this->units->removeAssociate(new RemoveAssociate($unit, $current->customer));
                }
            }
        }
        foreach ($desired as $customer) {
            $this->units->assignAssociate(new AssignAssociate($unit, $customer, $role));
        }
    }
}
