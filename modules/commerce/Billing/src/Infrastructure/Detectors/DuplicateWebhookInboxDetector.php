<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class DuplicateWebhookInboxDetector
{
    /** @return list<string> */
    public function webhookIds(): array
    {
        OwnerAdmission::require('commerce.infrastructure.detectors.duplicatewebhookinboxdetector.webhookIds');

        return ModelSnapshot::stringList(DB::table('bil_payment_webhooks')
            ->select('id')
            ->whereIn(DB::raw('(provider, external_event_id)'), function (Builder $query): void {
                $query->select('provider', 'external_event_id')
                    ->from('bil_payment_webhooks')
                    ->groupBy('provider', 'external_event_id')
                    ->havingRaw('COUNT(*) > 1');
            })
            ->orderBy('id')->pluck('id')->all());
    }
}
