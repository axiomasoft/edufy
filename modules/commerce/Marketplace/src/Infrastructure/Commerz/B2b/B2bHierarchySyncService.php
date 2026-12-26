<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\B2b;

use Billing\Contracts\Segments\CanonicalRef;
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
use Commerz\Schema\TableNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class B2bHierarchySyncService
{
    private const string APPROVAL_RULE = 'Edufy ministry approval';

    public function __construct(private BusinessUnits $units, private ApprovalFlows $approvals, private TableNames $tables) {}

    /**
     * Mirrors a school path supplied by the organization owners, with their complete role rosters.
     *
     * @param  array{id: string, name: string}  $ministry
     * @param  array{id: string, name: string, ministry_id: string}  $region
     * @param  array{id: string, name: string, ministry_id: string, region_id: string}  $school
     * @param  list<string>  $directors  Account UUIDs or canonical customer references
     * @param  list<string>  $ministryOfficials  Account UUIDs or canonical customer references
     */
    public function sync(array $ministry, array $region, array $school, array $directors, array $ministryOfficials): BusinessUnitView
    {
        if ($region['ministry_id'] !== $ministry['id'] || $school['ministry_id'] !== $ministry['id']
            || $school['region_id'] !== $region['id']) {
            throw new InvalidArgumentException('Organization path is inconsistent.');
        }
        foreach ([$ministry['id'], $region['id'], $school['id']] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Organization identifiers must be UUIDs.');
            }
        }

        $db = DB::connection($this->tables->connection());

        return $db->transaction(function () use ($db, $ministry, $region, $school, $directors, $ministryOfficials): BusinessUnitView {
            $ministryCode = 'ministry_'.strtolower($ministry['id']);
            $schoolCode = 'school_'.strtolower($school['id']);
            foreach ([$schoolCode, $ministryCode] as $code) {
                $db->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerce.b2b.'.$code]);
            }

            $root = $this->syncUnit($ministryCode, $ministry['name'], null);
            $branch = $this->syncUnit('region_'.strtolower($region['id']), $region['name'], $root);
            $unit = $this->syncUnit($schoolCode, $school['name'], $branch);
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

    private function syncUnit(string $code, string $name, ?BusinessUnitView $parent): BusinessUnitView
    {
        $unit = $this->units->findByCode($code);
        if ($unit === null) {
            return $this->units->create(new CreateBusinessUnit($code, $name, Currency::of('RUB'), $parent?->id));
        }
        if ($unit->depth > 10) {
            throw new LogicException('Existing business unit has a different organization path.');
        }
        if ($unit->parentId?->value !== $parent?->id->value) {
            if ($parent === null || ! str_starts_with($code, 'school_')) {
                throw new LogicException('Existing business unit has a different organization path.');
            }
            $unit = $this->transferSchool($unit, $parent);
        }

        return $unit->name === $name ? $unit : $this->units->update(new UpdateBusinessUnit($unit->id, name: $name));
    }

    private function transferSchool(BusinessUnitView $school, BusinessUnitView $region): BusinessUnitView
    {
        // Commerz exposes no reparent command. Rewrite its materialized hierarchy in the sync transaction.
        $db = DB::connection($this->tables->connection());
        $table = $this->tables->table('b2b_business_units');
        $subtree = $school->materializedPath.'%';
        $depthDelta = $region->depth + 1 - $school->depth;
        if ((int) $db->table($table)->where('materialized_path', 'like', $subtree)->max('depth') + $depthDelta > 10) {
            throw new LogicException('School transfer would exceed the maximum business unit depth.');
        }

        $table = $db->getQueryGrammar()->wrapTable($table);
        $db->update("
            UPDATE {$table}
            SET parent_id = CASE WHEN id = ?::uuid THEN ?::uuid ELSE parent_id END,
                root_id = ?::uuid,
                materialized_path = ? || substr(materialized_path, ?),
                depth = depth + ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE materialized_path LIKE ?
            ", [
            $school->id->value, $region->id->value, $region->rootId->value,
            $region->materializedPath.$school->id->value.'/', strlen($school->materializedPath) + 1, $depthDelta, $subtree,
        ]);

        return $this->units->get($school->id);
    }

    /** @param list<string> $accountIds */
    private function syncAssociates(BusinessUnitId $unit, AssociateRole $role, array $accountIds): void
    {
        $desired = [];
        foreach ($accountIds as $reference) {
            $id = Str::isUuid($reference) ? strtolower($reference) : CanonicalRef::commerzUserId($reference);
            if ($id === null) {
                throw new InvalidArgumentException('Associate accounts must be UUIDs or canonical customer references.');
            }
            $customer = CustomerRef::fromString(CanonicalRef::commerzUserRef($id));
            $desired[(string) $customer] = $customer;
        }
        foreach ($this->units->associates($unit, includeInherited: false) as $current) {
            $key = (string) $current->customer;
            if ($current->role === $role && (CanonicalRef::commerzUserId($key) !== null
                || ($current->customer->type === 'edufy' && Str::isUuid($current->customer->id)))) {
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
