<?php

declare(strict_types=1);

namespace Marketplace\Database\Seeders;

use Commerz\Money\Currency;
use Commerz\Operations\Contracts\Transactions;
use Commerz\Pricing\Markets\Contracts\Markets;
use Commerz\Pricing\Markets\Data\CreateMarket;
use Commerz\Pricing\Taxes\Contracts\Taxes;
use Commerz\Pricing\Taxes\Data\DefineTaxClass;
use Commerz\Pricing\Taxes\Data\DefineTaxZone;
use Commerz\Pricing\Taxes\Data\TaxZoneMember;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Contracts\Stores;
use Commerz\Stores\Data\ChannelId;
use Commerz\Stores\Data\CreateChannel;
use Commerz\Stores\Data\CreateStore;
use Commerz\Stores\Data\StoreId;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Models\AiCreditPack;

final class CommerzBaseStoresSeeder extends Seeder
{
    public const string SCHOOL_AI_PACK = 'EDUFY_AI_SCHOOL_TOPUP_1000';

    public function run(Transactions $transactions, Stores $stores, Channels $channels, Markets $markets, Taxes $taxes): void
    {
        $transactions->run(function () use ($stores, $channels, $markets, $taxes): void {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['marketplace.commerz_base_stores']);
            $currency = Currency::of('RUB');

            foreach ([
                ['edufy_main', 'b2c_web', 'ru_b2c', 'Edufy', true],
                ['edufy_b2b', 'b2b_procurement', 'ru_b2b', 'Edufy B2B', false],
            ] as [$storeCode, $channelCode, $marketCode, $name, $includeTax]) {
                $store = DB::table('cmz_stores')->where('code', $storeCode)->value('id');
                $storeId = $store === null
                    ? $stores->create(new CreateStore($storeCode, $name, $currency))->id
                    : new StoreId($store);

                $channel = DB::table('cmz_channels')->where(['store_id' => $storeId->value, 'code' => $channelCode])->value('id');
                $channelId = $channel === null
                    ? $channels->create(new CreateChannel($storeId, $channelCode, $name, [$currency], ['ru'], pricesIncludeTax: $includeTax))->id
                    : new ChannelId($channel);

                if (! DB::table('cmz_markets')->where('code', $marketCode)->exists()) {
                    $markets->create(new CreateMarket($marketCode, $name.' RU', $channelId, ['RU'], $currency, taxIncluded: $includeTax));
                }
            }

            if (! DB::table('cmz_tax_zones')->where('code', 'ru')->exists()) {
                $taxes->defineZone(new DefineTaxZone('ru', 'Россия', [new TaxZoneMember('RU')]));
            }
            foreach (['standard' => 'Основная ставка', 'reduced' => 'Пониженная ставка'] as $code => $name) {
                if (! DB::table('cmz_tax_classes')->where('code', $code)->exists()) {
                    $taxes->defineClass(new DefineTaxClass($code, $name));
                }
            }

            AiCreditPack::query()->firstOrCreate(['sku' => self::SCHOOL_AI_PACK], [
                'title' => 'Пакет на 1 000 ИИ-кредитов для школы',
                'credits_minor' => 10_000_000,
                'price_minor' => 100_000,
                'tax_class' => 'standard',
                'target_segment' => 'school_topup',
                'is_active' => false,
            ]);
        });
    }
}
