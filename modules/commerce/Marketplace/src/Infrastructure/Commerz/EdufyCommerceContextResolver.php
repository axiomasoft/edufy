<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Commerz\Context\CommerceContext;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\ChannelView;
use Commerz\Stores\Exceptions\ChannelArchived;
use Commerz\Stores\Exceptions\ChannelNotFound;
use Illuminate\Support\Facades\DB;

final readonly class EdufyCommerceContextResolver implements ContextResolver
{
    public function __construct(private Channels $channels, private SchoolPortalProvisioner $portals) {}

    public function resolve(?ChannelId $channel = null): CommerceContext
    {
        $base = $this->baseChannel($channel);
        if ($base === null) {
            $portal = $this->portals->activePortal($channel);
            $view = $this->activeChannel(new ChannelId($portal->channel_id));
        } else {
            $view = $this->activeChannel(new ChannelId($base));
        }

        return CommerceContext::for($view->id, $view->defaultCurrency, $view->defaultLocale);
    }

    public function resolvePublicSchoolPortal(): CommerceContext
    {
        $portal = $this->portals->activePublicPortal();
        $view = $this->activeChannel(new ChannelId($portal->channel_id));

        return CommerceContext::for($view->id, $view->defaultCurrency, $view->defaultLocale);
    }

    private function baseChannel(?ChannelId $channel): ?string
    {
        if ($channel === null && $this->portals->currentSchoolId() !== null) {
            return null;
        }

        $query = DB::table('cmz_channels')
            ->join('cmz_stores', 'cmz_stores.id', '=', 'cmz_channels.store_id')
            ->where('cmz_stores.status', 'active')
            ->where('cmz_channels.status', 'active');

        if ($channel === null) {
            return $query->where('cmz_stores.code', 'edufy_main')->where('cmz_channels.code', 'b2c_web')->value('cmz_channels.id');
        }

        $baseQuery = fn () => DB::table('cmz_channels')
            ->join('cmz_stores', 'cmz_stores.id', '=', 'cmz_channels.store_id')
            ->where('cmz_stores.status', 'active')
            ->where('cmz_channels.status', 'active')
            ->where('cmz_channels.id', $channel->value);

        return $baseQuery()->where(['cmz_stores.code' => 'edufy_main', 'cmz_channels.code' => 'b2c_web'])->value('cmz_channels.id')
            ?? $baseQuery()->where(['cmz_stores.code' => 'edufy_b2b', 'cmz_channels.code' => 'b2b_procurement'])->value('cmz_channels.id');
    }

    private function activeChannel(ChannelId $id): ChannelView
    {
        try {
            return $this->channels->assertActive($id);
        } catch (ChannelArchived|ChannelNotFound) {
            abort(403, 'cross_school_commerce_forbidden');
        }
    }
}
