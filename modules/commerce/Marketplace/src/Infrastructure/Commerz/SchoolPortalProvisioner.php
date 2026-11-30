<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Closure;
use Commerz\Money\Currency;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Commerz\Stores\Exceptions\ChannelArchived;
use Commerz\Stores\Exceptions\ChannelNotFound;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Marketplace\Domain\Models\SchoolPortal;
use Tenant\Contracts\Runtime\TenantRuntime;

final readonly class SchoolPortalProvisioner
{
    /** @param (Closure(string, string): bool)|null $schoolPortalEntitlement */
    public function __construct(
        private TenantRuntime $runtime,
        private Stores $stores,
        private Channels $channels,
        private Transactions $transactions,
        private ?Closure $schoolPortalEntitlement = null,
    ) {}

    public function provision(string $schoolId, string $slug, string $name): SchoolPortal
    {
        $schoolId = strtolower($schoolId);
        abort_unless($this->currentSchoolId() === $schoolId, 403, 'cross_school_commerce_forbidden');
        abort_unless(preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1 && strlen($slug) <= 120, 422, 'invalid_school_portal_slug');
        $this->requireEntitlement($schoolId);

        try {
            return $this->transactions->run(function () use ($schoolId, $slug, $name): SchoolPortal {
                $db = (new SchoolPortal)->getConnection();
                $db->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['marketplace.school_portal:'.$schoolId]);

                $portal = SchoolPortal::query()->find($schoolId);
                if ($portal !== null) {
                    return $portal;
                }

                $currency = Currency::of('RUB');
                $store = $this->stores->create(new CreateStore('school_'.$schoolId, $name, $currency));
                $channel = $this->channels->create(new CreateChannel(
                    $store->id, 'school_portal_'.$schoolId, $name, [$currency], ['ru'], pricesIncludeTax: true,
                ));

                return SchoolPortal::query()->create([
                    'school_id' => $schoolId,
                    'store_id' => $store->id->value,
                    'channel_id' => $channel->id->value,
                    'slug' => $slug,
                    'status' => 'active',
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, 'school_portal_conflict');
        }
    }

    public function activePortal(?ChannelId $requestedChannel = null): SchoolPortal
    {
        $schoolId = $this->currentSchoolId();
        abort_if($schoolId === null, 403, 'cross_school_commerce_forbidden');

        $portal = SchoolPortal::query()->where('status', 'active')->find($schoolId);
        abort_if($portal === null || ($requestedChannel !== null && $portal->channel_id !== $requestedChannel->value),
            403, 'cross_school_commerce_forbidden');
        try {
            $channel = $this->channels->assertActive(new ChannelId($portal->channel_id));
        } catch (ChannelArchived|ChannelNotFound) {
            abort(403, 'cross_school_commerce_forbidden');
        }
        abort_unless($channel->store->value === $portal->store_id, 403, 'cross_school_commerce_forbidden');
        $this->requireEntitlement($schoolId);

        return $portal;
    }

    public function currentSchoolId(): ?string
    {
        $identity = $this->runtime->current()->context?->identity;

        return $identity?->namespace === 'school' && Str::isUuid($identity->id) ? strtolower($identity->id) : null;
    }

    private function requireEntitlement(string $schoolId): void
    {
        if ($this->schoolPortalEntitlement === null) {
            throw new CapabilityUnavailable('commerce.marketplace.school_portal.entitlement', 'commerce', 'billing_school_portal_entitlement_port_missing');
        }
        abort_unless(($this->schoolPortalEntitlement)($schoolId, 'platform.school_portal'), 403, 'school_portal_entitlement_required');
    }
}
