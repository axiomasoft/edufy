<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;

final readonly class TarifflerPoolRefRepository
{
    public function __construct(private ConfigureFunding $funding) {}

    public function ensure(string $space, Ref $owner, string $suffix, string $meterKey, PoolMode $mode,
        FundingCalendar $calendar, callable $proof, ?string $capacity = null): string
    {
        $key = self::businessRef($owner, $suffix);
        $meter = DB::table('trf_meters')->where(['space_id' => $space, 'meter_key' => $meterKey, 'version' => '1'])->value('id');
        if ($meter === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        $row = DB::table('bil_tariffler_pool_refs')->where('business_ref', $key)->first();
        if ($row !== null) {
            if ($row->space_id !== $space || $row->meter_id !== $meter) {
                throw new WireException(ErrorCode::Conflict);
            }
            if ($capacity !== null && DB::table('trf_pool_balances')->where(['space_id' => $space,
                'pool_id' => $row->pool_uuid, 'mode' => $mode->value])->value('granted') !== $capacity) {
                throw new WireException(ErrorCode::Conflict);
            }

            return $row->pool_uuid;
        }

        $input = ConfigureFunding::poolInput($owner, $meter, $mode, $calendar, $capacity);
        $admin = $proof(ConfigureFunding::REGISTER_POOL, $key, 0, $input);
        $uuid = self::result($this->funding->registerPool($admin, $owner, $meter, $mode, $calendar, $capacity));
        DB::table('bil_tariffler_pool_refs')->insert(['business_ref' => $key, 'pool_uuid' => $uuid,
            'space_id' => $space, 'owner_type' => $owner->type, 'owner_id' => $owner->externalId, 'meter_id' => $meter]);

        return $uuid;
    }

    public function hasVerifiedProfile(Ref $owner, bool $lock = false): bool
    {
        $profiles = DB::table('bil_billing_profiles as p')->join('bil_legal_entities as e', 'e.id', '=', 'p.legal_entity_id')
            ->where(['e.owner_type' => $owner->type, 'e.owner_id' => $owner->externalId, 'e.status' => 'verified',
                'p.is_default' => true])->whereNull('p.archived_at');
        if ($lock) {
            $profiles->sharedLock();
        }

        return $profiles->first(['p.id']) !== null;
    }

    public static function businessRef(Ref $owner, string $suffix): string
    {
        return 'pool:'.$owner->type.':'.$owner->externalId.':'.$suffix;
    }

    public function get(string $space, Ref $owner, string $suffix = 'ai_credits'): object
    {
        return DB::table('bil_tariffler_pool_refs')->where(['space_id' => $space, 'business_ref' => self::businessRef($owner, $suffix)])
            ->first() ?? throw new WireException(ErrorCode::NotFound);
    }

    public static function result(CommandReceipt $receipt): string
    {
        if ($receipt->resultCode !== CommandResultCode::Succeeded || $receipt->resultRef === null) {
            throw new WireException($receipt->resultCode === CommandResultCode::Busy ? ErrorCode::Unavailable : ErrorCode::Conflict);
        }

        return $receipt->resultRef;
    }
}
