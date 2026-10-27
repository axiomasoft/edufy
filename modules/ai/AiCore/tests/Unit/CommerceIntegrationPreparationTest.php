<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Infrastructure\Clients\Commerce\HttpAgentEntitlements;
use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use AiCore\Infrastructure\Clients\Commerce\HttpCreditActivity;
use Edufy\Testing\ServiceTestCase;
use LogicException;

/** Prepared Billing composition stays unbound even when its operations are declared. */
final class CommerceIntegrationPreparationTest extends ServiceTestCase
{
    public function test_declared_consolidated_reads_keep_the_existing_commerce_adapters_bound(): void
    {
        $manifest = json_decode((string) file_get_contents($this->root().'/apps/ai/service.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['commerce.credit_accounts.resolve', 'commerce.ledger.read', 'commerce.credit_ledger_query.entries_for'] as $id) {
            self::assertContains($id, $manifest['consumes']['http']);
        }
        $saved = [getenv('AI_COMMERCE_URL'), getenv('AI_COMMERCE_CREDENTIAL')];
        try {
            putenv('AI_COMMERCE_URL=https://commerce.invalid');
            putenv('AI_COMMERCE_CREDENTIAL='.str_repeat('x', 40));
            foreach ([CommerceReservations::class => HttpCommerceReservations::class,
                CreditLedgerQuery::class => HttpCreditActivity::class,
                EntitlementPort::class => HttpAgentEntitlements::class] as $port => $adapter) {
                self::assertSame($adapter, $this->app->make($port)::class);
            }
        } finally {
            foreach (['AI_COMMERCE_URL', 'AI_COMMERCE_CREDENTIAL'] as $i => $name) {
                putenv($saved[$i] === false ? $name : $name.'='.$saved[$i]);
            }
        }
    }

    private function root(): string
    {
        for ($root = __DIR__; ! is_dir($root.'/contracts/_shared'); $root = dirname($root)) {
            if ($root === dirname($root)) {
                throw new LogicException('contracts not found');
            }
        }

        return $root;
    }
}
