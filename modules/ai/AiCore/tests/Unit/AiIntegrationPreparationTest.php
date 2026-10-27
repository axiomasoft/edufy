<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use LogicException;
use PHPUnit\Framework\TestCase;

/** Inventory evidence only: no HTTP, database, consumer activation or integration readiness claim. */
final class AiIntegrationPreparationTest extends TestCase
{
    private const CALLERS = [
        'ai.runs.request' => ['content', 'moderation', 'school'],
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
            foreach (['content', 'moderation', 'school'] as $service) {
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
