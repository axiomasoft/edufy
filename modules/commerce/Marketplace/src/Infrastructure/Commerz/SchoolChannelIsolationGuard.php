<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Closure;
use Commerz\Links\Contracts\LinkRegistry;
use Commerz\Links\Data\EntityLink;
use Commerz\Links\Data\LinkDefinition;
use Commerz\Links\Enums\CascadeUnlinkPolicy;
use Commerz\Links\Enums\LinkCardinality;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Exceptions\ChannelArchived;
use Commerz\Stores\Exceptions\ChannelNotFound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Domain\Models\SchoolPortal;
use Tenant\Contracts\Runtime\TenantRuntime;

/** @internal School portal operations enter through SchoolPortalProvisioner. */
final readonly class SchoolChannelIsolationGuard
{
    private const array TABLES = [
        'product' => 'cmz_products',
        'category' => 'cmz_categories',
        'price_list' => 'cmz_price_lists',
        'promotion' => 'cmz_promotions',
        'coupon' => 'cmz_coupons',
        'order' => 'cmz_orders',
        'order_group' => 'cmz_order_groups',
        'quote' => 'cmz_b2b_negotiated_quotes',
        'quote_request' => 'cmz_b2b_quote_requests',
        'staged_quote' => 'cmz_b2b_staged_quotes',
    ];

    public function __construct(
        private TenantRuntime $runtime,
        private Channels $channels,
        private LinkRegistry $links,
        private Transactions $transactions,
    ) {
        foreach (array_keys(self::TABLES) as $type) {
            $code = self::linkCode($type);
            if (! $this->links->hasDefinition($code)) {
                $this->links->define(new LinkDefinition($code, $type, 'school',
                    LinkCardinality::ManyToOne, CascadeUnlinkPolicy::Restrict));
            }
        }
    }

    public function currentSchoolId(): ?string
    {
        $identity = $this->runtime->current()->context?->identity;

        return $identity?->namespace === 'school' && Str::isUuid($identity->id) ? strtolower($identity->id) : null;
    }

    public function activePortal(?ChannelId $requestedChannel): SchoolPortal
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

        return $portal;
    }

    /**
     * Run a host-owned create operation and bind its newly allocated entity in the same transaction.
     *
     * @template T of object
     *
     * @param  Closure(ChannelId): T  $create
     * @return T
     */
    public function create(string $type, SchoolPortal $portal, Closure $create): object
    {
        abort_unless(isset(self::TABLES[$type]), 403, 'cross_school_commerce_forbidden');
        $channel = new ChannelId($portal->channel_id);

        return $this->transactions->run(function () use ($type, $channel, $portal, $create): object {
            $entity = $create($channel);
            $id = (string) $entity->id;
            $code = self::linkCode($type);
            abort_unless(Str::isUuid($id) && DB::table(self::TABLES[$type])->where('id', $id)->lockForUpdate()->first(['id']),
                403, 'cross_school_commerce_forbidden');
            $this->assertEntityChannel($type, $id, $portal);
            $links = $this->links->linksForMany($code, [$id])[$id] ?? [];
            if ($links === []) {
                $this->links->link($code, $id, $portal->school_id, extra: [
                    'owner_school_id' => $portal->school_id,
                    'channel_id' => $channel->value,
                ]);
            } else {
                $this->assertSchoolLink($links, $portal);
            }

            return $entity;
        });
    }

    /** @param Closure(): mixed $read */
    public function read(string $type, string $id, SchoolPortal $portal, Closure $read): mixed
    {
        $this->assertOwned($type, strtolower($id), $portal);

        return $read();
    }

    /** @param Closure(): mixed $write */
    public function write(string $type, string $id, SchoolPortal $portal, Closure $write): mixed
    {
        $id = strtolower($id);

        return $this->transactions->run(function () use ($type, $id, $portal, $write): mixed {
            $this->assertOwned($type, $id, $portal);
            $result = $write();
            $this->assertEntityChannel($type, $id, $portal);

            return $result;
        });
    }

    private function assertOwned(string $type, string $id, SchoolPortal $portal): void
    {
        abort_unless(isset(self::TABLES[$type]) && Str::isUuid($id), 403, 'cross_school_commerce_forbidden');

        $this->assertSchoolLink($this->links->linksForMany(self::linkCode($type), [$id])[$id] ?? [], $portal);
        $this->assertEntityChannel($type, $id, $portal);
    }

    /** @param list<EntityLink> $links */
    private function assertSchoolLink(array $links, SchoolPortal $portal): void
    {
        abort_unless(count($links) === 1
            && $links[0]->rightId === $portal->school_id
            && ($links[0]->extra['owner_school_id'] ?? null) === $portal->school_id
            && ($links[0]->extra['channel_id'] ?? null) === $portal->channel_id, 403, 'cross_school_commerce_forbidden');
    }

    private function assertEntityChannel(string $type, string $id, SchoolPortal $portal): void
    {
        abort_unless(Str::isUuid($id), 403, 'cross_school_commerce_forbidden');
        $entity = DB::table(self::TABLES[$type])->where('id', $id);
        $channel = $portal->channel_id;

        $allowed = match ($type) {
            'order', 'order_group' => $entity->where('channel_id', $channel)->where('store_id', $portal->store_id)->exists(),
            'quote', 'quote_request' => $entity->where('channel_id', $channel)->exists(),
            'staged_quote' => $entity->whereIn('quote_request_id', DB::table('cmz_b2b_quote_requests')->where('channel_id', $channel)->select('id'))->exists(),
            'product' => $entity->exists() && ! DB::table('cmz_listings')->where('product_id', $id)->where('channel_id', '<>', $channel)->exists(),
            'price_list' => $this->assignedOnlyTo('cmz_price_list_channels', 'price_list_id', $id, $channel),
            'promotion' => $this->assignedOnlyTo('cmz_promotion_channels', 'promotion_id', $id, $channel),
            'coupon' => $this->assignedOnlyTo('cmz_promotion_channels', 'promotion_id', (string) $entity->value('promotion_id'), $channel),
            'category' => $entity->exists(),
        };

        abort_unless($allowed, 403, 'cross_school_commerce_forbidden');
    }

    private function assignedOnlyTo(string $table, string $column, string $id, string $channel): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }
        $assignments = DB::table($table)->where($column, $id);

        return (clone $assignments)->where('channel_id', $channel)->exists()
            && ! $assignments->where('channel_id', '<>', $channel)->exists();
    }

    private static function linkCode(string $type): string
    {
        return 'edufy.owner_school_id.'.$type;
    }
}
