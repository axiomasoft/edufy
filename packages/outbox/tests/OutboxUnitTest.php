<?php

declare(strict_types=1);

namespace Edufy\Outbox\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Events\EventEnvelopeCodec;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Outbox\OutboxSettings;
use Edufy\Outbox\Tests\Fixtures\FxRegistry;
use Illuminate\Container\Container;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

/** B1.1 owner-local registry, E1 codec, relay settings, and the event contracts of every producer registry (no DB). */
final class OutboxUnitTest extends TestCase
{
    public function test_registry_resolves_only_local_handlers_and_lists_remote_recipients(): void
    {
        $registry = FxRegistry::make(new Container);
        $entry = $registry->definition('fx.thing.happened', 1);

        self::assertSame(['fx.local_probe'], $entry['subscribers']);
        self::assertSame([FxRegistry::REMOTE], $entry['remote_subscribers']);
        self::assertIsCallable($registry->subscriber('fx.local_probe'));
        $this->expectException(LogicException::class);
        $registry->subscriber(FxRegistry::REMOTE);
    }

    public function test_a_local_subscriber_without_handler_is_an_error(): void
    {
        $this->expectExceptionMessage('Подписчик не имеет обработчика.');
        FxRegistry::make(new Container, ['fx.local_probe', 'fx.missing_handler']);
    }

    public function test_a_malformed_remote_key_is_an_error(): void
    {
        $this->expectException(LogicException::class);
        FxRegistry::make(new Container, ['fx.local_probe', 'Not-A-Key']);
    }

    public function test_codec_encodes_the_e1_envelope_and_decodes_it_back(): void
    {
        $occurred = new DateTimeImmutable('2026-10-10 12:34:56.123456', new DateTimeZone('Europe/Moscow'));
        $data = new EventEnvelopeData(eventId: '01920000-0000-7000-8000-0000000000e1', name: 'fx.thing.happened', schemaVersion: 1,
            occurredAt: $occurred, schoolId: '01920000-0000-7000-8000-0000000000a1', actor: ['type' => 'user', 'id' => '01920000-0000-7000-8000-0000000000c1'],
            payload: ['thing_id' => '01920000-0000-7000-8000-0000000000f1']);

        $envelope = EventEnvelopeCodec::encode($data, 'school', correlationId: '01920000-0000-7000-8000-0000000000d1');

        self::assertSame(['event_id', 'name', 'version', 'producer', 'occurred_at', 'correlation_id', 'causation_id', 'scope', 'aggregate_id', 'revision', 'payload'], array_keys($envelope));
        self::assertSame('2026-10-10T09:34:56.123456Z', $envelope['occurred_at']);
        self::assertSame(['type' => 'school', 'owner' => 'school', 'id' => '01920000-0000-7000-8000-0000000000a1', 'purpose' => 'event.delivery'], $envelope['scope']);
        $back = EventEnvelopeCodec::decode($envelope);
        self::assertSame([$data->eventId, $data->name, 1, $data->schoolId, $data->payload], [$back->eventId, $back->name, $back->schemaVersion, $back->schoolId, $back->payload]);
        self::assertSame(['type' => 'system', 'id' => null], $back->actor, 'the actor stays in the producer audit, not in E1');
        self::assertSame($occurred->getTimestamp(), $back->occurredAt->getTimestamp());

        $platform = EventEnvelopeCodec::encode(new EventEnvelopeData($data->eventId, $data->name, 1, $occurred, null, ['type' => 'system', 'id' => null], []), 'platform');
        self::assertSame(['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'event.delivery'], $platform['scope']);
        $this->expectException(InvalidArgumentException::class);
        EventEnvelopeCodec::encode($data, 'Bad-Producer');
    }

    public function test_settings_have_the_former_platform_defaults_and_bounds(): void
    {
        $defaults = OutboxSettings::fromConfig([]);
        self::assertSame([100, 8, 5, 15, 300], [$defaults->batchSize, $defaults->maxAttempts, $defaults->backoffBaseSeconds, $defaults->deadLetterAlertAfterMinutes, $defaults->claimTimeoutSeconds]);
        self::assertSame(20, OutboxSettings::fromConfig(['batch_size' => '20'])->batchSize);
        $this->expectException(LogicException::class);
        OutboxSettings::fromConfig(['max_attempts' => 0]);
    }

    /**
     * The event schema is independent of handler classes: every contract contracts/<producer>/events/<name>/v<N> matches
     * the payload declared by the producer's own registry (field set, required, type), so what the owner outbox
     * validates is what the wire contract promises.
     */
    public function test_every_event_contract_matches_its_producer_registry(): void
    {
        $root = dirname(__DIR__, 3);
        $registry = [];
        foreach (glob($root.'/modules/*/*/resources/events-registry.json') ?: [] as $file) {
            $producer = explode('/', substr($file, strlen($root.'/modules/')))[0];
            foreach (json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['events'] ?? [] as $event) {
                $registry[$producer.'|'.$event['name'].'|'.$event['schema_version']] = $event;
            }
        }
        $contracts = glob($root.'/contracts/*/events/*/v*.schema.json') ?: [];
        self::assertNotEmpty($contracts);
        foreach ($contracts as $file) {
            [$producer, , $name, $v] = explode('/', substr($file, strlen($root.'/contracts/')));
            $version = (int) substr($v, 1);
            $event = $registry[$producer.'|'.$name.'|'.$version] ?? null;
            self::assertNotNull($event, "{$file}: no event {$name}/v{$version} in a registry of {$producer}");
            $schema = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['const' => $name], $schema['properties']['name']);
            self::assertSame(['const' => $version], $schema['properties']['version']);
            self::assertSame(['const' => $producer], $schema['properties']['producer']);
            $payload = $schema['properties']['payload'];
            self::assertFalse($payload['additionalProperties'] ?? true, "{$name}: payload must be closed");
            $declared = [];
            $required = [];
            foreach ($event['payload_fields'] as $field) {
                $declared[$field['name']] = self::registryType($field);
                if ($field['required'] ?? true) {
                    $required[] = $field['name'];
                }
            }
            $actual = array_map(self::contractType(...), $payload['properties'] ?? []);
            ksort($declared);
            ksort($actual);
            self::assertSame($declared, $actual, "{$name}/v{$version}: payload fields/types differ from the registry");
            $contractRequired = $payload['required'] ?? [];
            sort($required);
            sort($contractRequired);
            self::assertSame($required, $contractRequired, "{$name}/v{$version}: required payload fields differ from the registry");
        }
    }

    /** @param array<string, mixed> $field */
    private static function registryType(array $field): string
    {
        return $field['type'] === 'enum' ? 'enum:'.implode(',', $field['values'] ?? []) : $field['type'];
    }

    /** @param array<string, mixed> $schema */
    private static function contractType(array $schema): string
    {
        foreach ($schema['anyOf'] ?? [] as $option) {
            if (($option['type'] ?? null) !== 'null') {
                return self::contractType($option);
            }
        }
        if (isset($schema['enum'])) {
            return 'enum:'.implode(',', array_values(array_filter($schema['enum'], static fn (mixed $v): bool => $v !== null)));
        }
        $type = is_array($schema['type'] ?? null) ? array_values(array_diff($schema['type'], ['null']))[0] ?? null : ($schema['type'] ?? null);

        return match (true) {
            ($schema['format'] ?? null) === 'uuid' => 'uuid',
            ($schema['format'] ?? null) === 'date' => 'date',
            ($schema['format'] ?? null) === 'date-time' => 'datetime',
            default => (string) $type,
        };
    }
}
