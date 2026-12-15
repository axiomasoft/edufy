<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditReservations;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use Edufy\Wire\Contracts\ContractCatalog;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Inventory evidence only: no HTTP, database, consumer activation or integration readiness claim. */
final class AiIntegrationPreparationTest extends TestCase
{
    private const CALLERS = [
        'ai.runs.request' => ['content', 'files', 'moderation', 'school'],
        'ai.runs.read' => ['content', 'moderation', 'school'],
        'ai.runs.decide' => ['school'],
        'ai.agents.read' => ['content'],
    ];

    public function test_owner_declares_every_contract_operation_including_prepared_and_legacy_operations(): void
    {
        $operations = $this->json('contracts/ai/http/v1/operations.json')['operations'];
        $provided = $this->json('apps/ai/service.json')['provides']['http'];
        self::assertCount(count(array_unique($provided)), $provided);
        self::assertEqualsCanonicalizing(array_column($operations, 'id'), $provided);
        foreach (array_keys(self::CALLERS) as $id) {
            self::assertContains($id, $provided, $id.' must be declared without retiring legacy operations');
        }
    }

    public function test_caller_declarations_match_the_prepared_adapters_and_contract_ports(): void
    {
        $operations = array_column($this->json('contracts/ai/http/v1/operations.json')['operations'], null, 'id');
        foreach (self::CALLERS as $id => $callers) {
            self::assertEqualsCanonicalizing($callers, array_values(array_unique(array_column($operations[$id]['ports'], 'consumer_service'))), $id);
            foreach (['content', 'files', 'moderation', 'school'] as $service) {
                $consumed = $this->json('apps/'.$service.'/service.json')['consumes']['http'];
                self::assertSame(in_array($service, $callers, true), in_array($id, $consumed, true), $service.' -> '.$id);
                self::assertCount(count(array_unique($consumed)), $consumed);
            }
        }
    }

    public function test_preparation_retains_command_idempotency_and_requires_explicit_owner_grants(): void
    {
        $operations = array_column($this->json('contracts/ai/http/v1/operations.json')['operations'], null, 'id');
        foreach (['ai.runs.request', 'ai.runs.decide'] as $id) {
            self::assertTrue($operations[$id]['idempotent']);
            self::assertSame(30, $operations[$id]['idempotency_retention_days']);
        }
        $wire = require $this->root().'/modules/ai/AiCore/config/wire.php';
        self::assertSame([], $wire['credentials'], 'Declarations must not grant callers production access.');
    }

    public function test_implemented_ai_and_commerce_operations_retain_owner_contract_references(): void
    {
        foreach (['ai' => array_keys(self::CALLERS),
            'commerce' => ['commerce.credit_accounts.resolve', 'commerce.ledger.read']] as $owner => $ids) {
            $operations = array_column($this->json('contracts/'.$owner.'/http/v1/operations.json')['operations'], null, 'id');
            foreach ($ids as $id) {
                self::assertSame('contract:'.$id, $operations[$id]['implemented_in']);
                self::assertSame('active', $operations[$id]['status'], 'Metadata repair must preserve existing implementation status.');
            }
        }
    }

    public function test_reservation_contract_methods_are_declared_on_the_consumer_port(): void
    {
        $operations = $this->json('contracts/commerce/http/v1/operations.json')['operations'];
        self::assertContains(CreditReservations::class, class_implements(CommerceReservations::class));
        $legacy = ['reserve', 'capture', 'release', 'renew', 'status'];
        $metered = ['budgetPreview', 'reserveV2', 'authorizeDispatch', 'captureV2', 'recordOverdraftV2',
            'refundV2', 'releaseV2', 'renewV2', 'statusV2'];
        $methods = [];
        foreach ($operations as $operation) {
            if (! str_starts_with($operation['id'], 'commerce.reservations.')) {
                continue;
            }
            foreach ($operation['ports'] as $port) {
                if ($port['consumer_service'] !== 'ai') {
                    continue;
                }
                $expected = in_array($port['method'], $legacy, true)
                    ? CommerceReservations::class : EdufyTarifflerQuotaDebitAdapter::class;
                self::assertSame($expected, $port['port']);
                $method = new ReflectionMethod($port['port'], $port['method']);
                self::assertSame($port['port'], $method->getDeclaringClass()->getName());
                $methods[] = $port['method'];
            }
        }
        self::assertEqualsCanonicalizing([...$legacy, ...$metered], $methods);
    }

    public function test_agent_price_schema_keeps_decimal_validation_without_backslashes(): void
    {
        $schema = $this->json('contracts/ai/http/v1/agents.read.response.schema.json');
        $pattern = $schema['properties']['data']['properties']['agents']['items']['properties']['credit_price']['pattern'];
        self::assertStringNotContainsString('\\', $pattern);
        $operations = array_column($this->json('contracts/ai/http/v1/operations.json')['operations'], null, 'id');
        $response = $operations['ai.agents.read']['examples']['response'];
        $validator = (new ContractCatalog($this->root().'/contracts'))->validator();
        foreach (['0.0000', '12.3400', null] as $price) {
            $response['data']['agents'] = [['agent_code' => 'lesson_summary', 'credit_price' => $price]];
            self::assertSame([], $validator->validate($response, $schema['$id']));
        }
        foreach (['1x0000', '1', '-1.0000', '1.00000', '1.000', ''] as $price) {
            $response['data']['agents'][0]['credit_price'] = $price;
            self::assertNotSame([], $validator->validate($response, $schema['$id']), $price);
        }
    }

    public function test_current_ai_and_commerce_clients_consume_existing_owner_contract_operations(): void
    {
        foreach (['ai' => ['identity.principals.validate', 'commerce.credit_accounts.resolve', 'commerce.ledger.read',
            'commerce.reservations.reserve'],
            'commerce' => ['moderation.case_status.read', 'moderation.prescreen.request', 'moderation.sanctions.check']] as $consumer => $ids) {
            $consumed = $this->json('apps/'.$consumer.'/service.json')['consumes']['http'];
            self::assertCount(count(array_unique($consumed)), $consumed);
            foreach ($ids as $id) {
                $owner = explode('.', $id)[0];
                self::assertContains($id, $consumed, $consumer.' -> '.$id);
                self::assertContains($id, array_column($this->json('contracts/'.$owner.'/http/v1/operations.json')['operations'], 'id'));
            }
        }
    }

    public function test_ai_declares_and_documents_every_owner_event_including_run_completion(): void
    {
        $events = [];
        foreach (glob($this->root().'/contracts/ai/events/*/v*.schema.json') ?: [] as $path) {
            $schema = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ai', $schema['properties']['producer']['const']);
            $events[] = $schema['properties']['name']['const'];
        }
        $provided = $this->json('apps/ai/service.json')['provides']['events'];
        self::assertContains('aicore.run.completed', $provided);
        self::assertCount(count(array_unique($provided)), $provided);
        self::assertEqualsCanonicalizing(array_unique($events), $provided);
        $document = $this->json('contracts/ai/events/asyncapi.generated.json');
        self::assertEqualsCanonicalizing($events, array_column($document['channels'], 'address'));
        $key = 'aicore.run.completed.v1';
        $channel = $document['channels'][$key];
        self::assertSame('aicore.run.completed/v1.schema.json', $channel['messages'][$key]['payload']['schema']['$ref']);
        self::assertSame([], $channel['x-edufy-consumers'], 'Declaring an existing event must not activate subscriptions.');
        self::assertSame('send', $document['operations'][$key]['action']);
        self::assertSame('#/channels/'.$key, $document['operations'][$key]['channel']['$ref']);
    }

    private function json(string $path): array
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
