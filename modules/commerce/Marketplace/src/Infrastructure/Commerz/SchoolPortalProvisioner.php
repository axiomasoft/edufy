<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Billing\Contracts\SchoolPortalEntitlementPort;
use Closure;
use Commerz\Money\Currency;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Illuminate\Database\UniqueConstraintViolationException;
use Marketplace\Domain\Models\SchoolPortal;

final readonly class SchoolPortalProvisioner
{
    public function __construct(
        private Stores $stores,
        private Channels $channels,
        private Transactions $transactions,
        private SchoolChannelIsolationGuard $isolation,
        private SchoolPortalEntitlementPort $entitlements,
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
                $db->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 701))', ['marketplace.school_portal:'.$schoolId]);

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
        $portal = $this->isolation->activePortal($requestedChannel);
        $this->requireEntitlement($portal->school_id);

        return $portal;
    }

    public function activePublicPortal(): SchoolPortal
    {
        $portal = $this->isolation->activePortal(null);
        abort_unless($this->entitlements->allowsPublicSchoolPortal($portal->school_id), 403, 'school_portal_entitlement_required');

        return $portal;
    }

    /**
     * @template T of object
     *
     * @param  Closure(ChannelId): T  $create
     * @return T
     */
    public function create(string $type, ChannelId $channel, Closure $create): object
    {
        return $this->isolation->create($type, $this->activePortal($channel), $create);
    }

    /** @param Closure(): mixed $read */
    public function read(string $type, string $id, ChannelId $channel, Closure $read): mixed
    {
        return $this->isolation->read($type, $id, $this->activePortal($channel), $read);
    }

    /** @param Closure(): mixed $write */
    public function write(string $type, string $id, ChannelId $channel, Closure $write): mixed
    {
        return $this->isolation->write($type, $id, $this->activePortal($channel), $write);
    }

    public function currentSchoolId(): ?string
    {
        return $this->isolation->currentSchoolId();
    }

    private function requireEntitlement(string $schoolId): void
    {
        abort_unless($this->entitlements->allowsSchoolPortal($schoolId), 403, 'school_portal_entitlement_required');
    }
}
