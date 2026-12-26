<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billing\Infrastructure\BilliumRust\SellerTenantSelection;
use Billing\Infrastructure\Tariffler\Relay\WindowPublisher;
use Illuminate\Console\Command;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Data\BillableWindow;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

final class SealQuotaWindowCommand extends Command
{
    protected $signature = 'billing:seal-quota-window {window} {generation=1}';

    protected $description = 'Verify the source closure, seal its window and bill the confirmed period';

    public function handle(BillableFeed $feed): int
    {
        $after = null;
        while ($windows = $feed->listWindows(config('tariffler.space_id'), $after)) {
            foreach ($windows as $window) {
                $after = $window->id;
                if ($window->id === $this->argument('window')) {
                    if (self::process($window, (int) $this->argument('generation'))) {
                        return self::SUCCESS;
                    }
                    $this->warn('source_completeness_pending');

                    return self::FAILURE;
                }
            }
        }
        $this->error('window_unavailable');

        return self::FAILURE;
    }

    public static function process(BillableWindow $window, int $generation): bool
    {
        $seller = $window->seller?->externalId;
        if ($seller === null) {
            throw new \DomainException('window_seller_unavailable');
        }

        return app(TenantRuntime::class)->run(SellerTenantSelection::forSeller($seller), new Purpose('billing:overage'),
            static function () use ($window, $generation) {
                $manifest = app(WindowPublisher::class)->publish($window, $generation);
                if ($manifest === null) {
                    return false;
                }
                app(RustOverageUsageRelay::class)->bill($manifest);

                return true;
            });
    }
}
