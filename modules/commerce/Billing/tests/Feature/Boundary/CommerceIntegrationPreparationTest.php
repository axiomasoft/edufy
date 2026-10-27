<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Boundary;

use Billing\Infrastructure\Messaging\BijectionRepairConsumer;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use LogicException;

/** Declaration and inactive delivery checks only; no integration or cutover approval. */
final class CommerceIntegrationPreparationTest extends ServiceTestCase
{
    public function test_owner_declares_consolidated_reads_and_retains_every_legacy_contract(): void
    {
        $operations = $this->document('contracts/commerce/http/v1/operations.json')['operations'];
        $provided = $this->document('apps/commerce/service.json')['provides']['http'];
        self::assertEqualsCanonicalizing(array_column($operations, 'id'), $provided);
        self::assertCount(count(array_unique($provided)), $provided);
        foreach (['commerce.credit_accounts.resolve', 'commerce.ledger.read',
            'commerce.credit_account_resolver.resolve', 'commerce.credit_ledger_query.entries_for',
            'commerce.credit_reservations.reserve', 'commerce.billing_metrics.record_bijection_repair'] as $id) {
            self::assertContains($id, $provided);
        }
        $paths = $this->document('contracts/commerce/http/v1/openapi.generated.json')['paths'];
        foreach (['commerce.credit_accounts.resolve', 'commerce.ledger.read', 'commerce.reservations.reserve'] as $id) {
            $operation = array_column($operations, null, 'id')[$id];
            $published = $paths[$operation['path']]['post'];
            self::assertSame($id, $published['operationId']);
            self::assertEqualsCanonicalizing(array_unique(array_map(
                static fn (array $port): string => $port['consumer_service'].'/'.$port['consumer_module'],
                $operation['ports'],
            )), $published['x-edufy-consumers']);
        }
    }

    public function test_prepared_callers_declare_exact_operations_without_retiring_legacy_reads(): void
    {
        $operations = array_column($this->document('contracts/commerce/http/v1/operations.json')['operations'], null, 'id');
        foreach (['ai' => ['commerce.credit_accounts.resolve', 'commerce.ledger.read', 'commerce.credit_ledger_query.entries_for'],
            'content' => ['commerce.reservations.reserve', 'commerce.credit_reservations.reserve'],
            'school' => ['commerce.credit_accounts.resolve', 'commerce.ledger.read',
                'commerce.credit_account_resolver.resolve', 'commerce.credit_ledger_query.entries_for']] as $service => $ids) {
            $consumed = $this->document('apps/'.$service.'/service.json')['consumes']['http'];
            self::assertCount(count(array_unique($consumed)), $consumed);
            foreach ($ids as $id) {
                self::assertContains($id, $consumed, $service.' -> '.$id);
                self::assertArrayHasKey($id, $operations);
            }
        }
        $reserve = $operations['commerce.reservations.reserve'];
        self::assertEqualsCanonicalizing(['ai', 'content'], array_column($reserve['ports'], 'consumer_service'));
        self::assertTrue($reserve['idempotent']);
        self::assertSame(30, $reserve['idempotency_retention_days']);
    }

    public function test_repair_event_declaration_does_not_import_or_subscribe_the_prepared_consumer(): void
    {
        $event = 'aicore.credit.bijection_repair';
        self::assertContains($event, $this->document('apps/ai/service.json')['provides']['events']);
        self::assertContains($event, $this->document('apps/commerce/service.json')['consumes']['events']);
        $schema = $this->document('contracts/ai/events/'.$event.'/v1.schema.json');
        self::assertSame($event, $schema['properties']['name']['const']);
        self::assertSame('ai', $schema['properties']['producer']['const']);
        $channel = $this->document('contracts/ai/events/asyncapi.generated.json')['channels'][$event.'.v1'];
        self::assertContains('commerce', $channel['x-edufy-consumers']);
        $registry = $this->app->make(EventRegistry::class);
        self::assertNotContains($event, array_column($registry->all(), 'name'));
        self::assertInstanceOf(BijectionRepairConsumer::class, $this->app->make(BijectionRepairConsumer::class));
        $this->expectException(CapabilityUnavailable::class);
        $registry->subscriber(BijectionRepairConsumer::CONSUMER_KEY);
    }

    public function test_manifest_preparation_does_not_grant_owner_credentials(): void
    {
        $wire = require $this->root().'/modules/commerce/Billing/config/wire.php';
        self::assertSame([], $wire['credentials']);
        self::assertSame([], config('commerce.wire.credentials'));
    }

    private function document(string $path): array
    {
        return json_decode((string) file_get_contents($this->root().'/'.$path), true, flags: JSON_THROW_ON_ERROR);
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
