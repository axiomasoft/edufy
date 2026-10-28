<?php

declare(strict_types=1);

namespace Notifications\Tests\Unit\Clients\Platform;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Mockery;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use Notifications\Infrastructure\Composition\NotificationsAdmission;
use Notifications\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Psr\Http\Message\RequestInterface;

final class LifecycleSchoolDirectoryBindingTest extends ServiceTestCase
{
    private const ACK = '01920000-0000-7000-8000-000000000001';

    private array $requests = [];

    public function test_defaults_off_and_preserves_unavailable_adapter_and_context_admission(): void
    {
        $this->configureBinding();
        $defaults = require dirname(__DIR__, 4).'/config/lifecycle-school-directory.php';
        $this->assertFalse($defaults['enabled']);
        $this->assertNull($defaults['url']);
        $this->assertNull($defaults['credential']['secret']);
        $root = dirname(__DIR__, 7);
        foreach (['architecture/manifests/capabilities.json', 'apps/notifications/bootstrap/catalog/capabilities.json'] as $path) {
            $catalog = json_decode(file_get_contents($root.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($catalog['capabilities']['notifications.platform.lifecycle_school_directory.read']['available']);
            $this->assertSame('notifications', $catalog['capabilities']['notifications.platform.lifecycle_school_directory.read']['owner']);
        }
        $manifest = json_decode(file_get_contents($root.'/architecture/manifests/capabilities.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['contexts', 'purge', 'erase', 'retention'] as $operation) {
            $this->assertFalse($manifest['capabilities']['notifications.lifecycle.'.$operation]['available']);
        }
        config(['notifications.lifecycle_school_directory.enabled' => false]);
        $this->app->bind(WireClient::class, function (): never {
            $this->fail('The disabled binding must not construct a transport.');
        });
        foreach (['local', 'testing', 'production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            $this->approval(['available' => true, 'owner' => 'notifications']);
            $this->assertRefuses(fn () => $this->app->make(LifecycleSchoolDirectory::class), 'notifications.lifecycle.contexts');
            // An existing context approval still resolves the unavailable adapter, even with legacy credentials set.
            $this->approval(null, ['notifications.lifecycle.contexts' => ['available' => true, 'owner' => 'platform']]);
            $directory = $this->app->make(LifecycleSchoolDirectory::class);
            $this->assertInstanceOf(PlatformLifecycleSchoolDirectory::class, $directory);
            $this->assertRefuses(fn () => $directory->schoolIds(), 'notifications.platform.lifecycle_school_directory.schoolIds');
        }
    }

    public function test_requires_exact_available_notifications_owned_operation_approval(): void
    {
        $this->configureBinding();
        $this->bindingRefuses('not_in_service_catalog');
        $this->approval(null, ['notifications.platform.lifecycle_school_directory.school_ids' => ['available' => true, 'owner' => 'notifications']]);
        $this->bindingRefuses('not_in_service_catalog');
        foreach ([false, null, 1, 'true'] as $available) {
            $this->approval(['available' => $available, 'owner' => 'notifications', 'reason' => 'fixture_not_approved']);
            $this->bindingRefuses('fixture_not_approved');
        }
        foreach (['platform', 'school', 'ai', null] as $owner) {
            $this->approval(['available' => true, 'owner' => $owner]);
            $this->bindingRefuses('ack_directory_approval_owner_mismatch');
        }
    }

    public function test_rejects_invalid_or_reused_credentials_without_unavailable_fallback(): void
    {
        $this->configureBinding();
        $this->approval(['available' => true, 'owner' => 'notifications']);
        $configuration = config('notifications.lifecycle_school_directory');
        foreach ([
            'enabled' => [null, 'true', 1, 'false'],
            'url' => [null, '', 'invalid', 'ftp://platform.invalid', 'https://user:pass@platform.invalid',
                'https://platform.invalid?credential=hidden', 'https://platform.invalid#fragment', "https://platform.invalid\n"],
            'credential' => [null, [], 'invalid'],
            'credential.secret' => [null, '', 'short', str_repeat(' ', 40), str_repeat('a', 31),
                ' '.str_repeat('a', 40), str_repeat('a', 40).' ', str_repeat('a', 40)."\n",
                str_repeat('a', 40)."\r\nX-Test: injected", str_repeat('a', 40)."\0", str_repeat('l', 40)],
            'credential.caller' => [null, 'school', 'NOTIFICATIONS'],
            'credential.owner' => [null, 'commerce'],
            'credential.operations' => [null, [], ['*'], ['platform.lifecycle_school_directory.school_ids'],
                ['platform.lifecycle_school_directory.read', 'platform.tenants.read'],
                ['platform.lifecycle_school_directory.read', 'platform.lifecycle_school_directory.read'],
                ['operation' => 'platform.lifecycle_school_directory.read']],
        ] as $field => $values) {
            foreach ($values as $value) {
                config(['notifications.lifecycle_school_directory' => $configuration]);
                config(['notifications.lifecycle_school_directory.'.$field => $value]);
                $this->bindingRefuses('ack_directory_configuration_incomplete');
            }
        }
    }

    public function test_cannot_activate_outside_local_or_testing_even_when_approved(): void
    {
        $this->configureBinding();
        $this->approval(['available' => true, 'owner' => 'notifications']);
        foreach (['production', 'staging', 'preview', 'Local'] as $environment) {
            $this->app->instance('env', $environment);
            $this->bindingRefuses('p46_acceptance_required');
        }
    }

    public function test_uses_dedicated_machine_transport_and_buffers_before_first_action(): void
    {
        $this->configureBinding();
        $this->approval(['available' => true, 'owner' => 'notifications']);
        $ids = array_map(self::school(...), array_reverse(range(1, 1001)));
        foreach (['local', 'testing'] as $environment) {
            $this->app->instance('env', $environment);
            $this->requests = [];
            $this->transport([self::page(array_slice($ids, 0, 1000), 1000, 1001), self::page([$ids[1000]], null, 1001)]);
            $directory = $this->app->make(LifecycleSchoolDirectory::class);
            $this->assertInstanceOf(HttpAcknowledgedLifecycleSchoolDirectory::class, $directory);
            $schools = $directory->schoolIds();
            $this->assertIsArray($schools);
            $this->assertCount(2, $this->requests);
            $this->assertSame($ids, $schools);
            foreach ($this->requests as $index => $request) {
                $this->assertSame('ack-platform.invalid', $request['host']);
                $this->assertSame('Bearer '.str_repeat('a', 40), $request['authorization']);
                $this->assertSame('/internal/v1/lifecycle-school-directory/read', $request['path']);
                $this->assertSame(['acknowledgement_id' => $index === 0 ? null : self::ACK,
                    'offset' => $index * 1000, 'limit' => 1000], $request['body']['payload']);
                $this->assertSame(['type' => 'platform', 'owner' => 'platform', 'id' => null,
                    'purpose' => 'lifecycle_school_directory.read'], $request['body']['scope']);
                $this->assertNull($request['body']['actor_credential']);
            }
        }
    }

    public function test_bound_client_refuses_incomplete_ack_and_owner_denials_before_actions(): void
    {
        $this->configureBinding();
        $this->approval(['available' => true, 'owner' => 'notifications']);
        $first = self::page([self::school(1)], 1, 2);
        foreach ([[$first, self::page([], null, 2)], [$first, new Response(401)],
            [$first, new Response(403)], [$first, new Response(503)]] as $pages) {
            $this->requests = [];
            $this->transport($pages);
            $this->assertUnavailableBeforeAction();
            $this->assertCount(2, $this->requests);
        }
    }

    public function test_uses_chassis_transaction_guard_on_every_page(): void
    {
        $this->configureBinding();
        $this->approval(['available' => true, 'owner' => 'notifications']);
        $level = 0;
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('transactionLevel')->andReturnUsing(static function () use (&$level): int {
            return $level;
        });
        $connection->shouldReceive('disconnect')->andReturnNull();
        $manager = Mockery::mock(DatabaseManager::class);
        $manager->shouldReceive('getConnections')->andReturn(['ack_fixture' => $connection]);
        $this->app->instance('db', $manager);
        foreach ([true, false] as $alreadyOpen) {
            $this->requests = [];
            $level = $alreadyOpen ? 1 : 0;
            $this->transport([static function (array $request) use (&$level): Response {
                $level = 1;

                return self::response($request, self::page([self::school(1)], 1, 2));
            }]);
            $this->assertUnavailableBeforeAction();
            $this->assertCount($alreadyOpen ? 0 : 1, $this->requests);
        }
    }

    public function test_read_approval_keeps_other_lifecycle_ports_and_admission_closed(): void
    {
        $this->configureBinding();
        $this->approval(['available' => true, 'owner' => 'notifications']);
        $this->transport([]);
        $this->assertInstanceOf(HttpAcknowledgedLifecycleSchoolDirectory::class, $this->app->make(LifecycleSchoolDirectory::class));
        foreach ([DataLifecycleRegistry::class => 'notifications.lifecycle.contexts',
            PartitionRetentionPort::class => 'notifications.lifecycle.purge',
            RetentionDays::class => 'notifications.lifecycle.retention'] as $port => $operation) {
            $this->assertRefuses(fn () => $this->app->make($port), $operation);
        }
        foreach (['contexts', 'purge', 'erase', 'retention'] as $operation) {
            $this->assertRefuses(fn () => NotificationsAdmission::require('notifications.lifecycle.'.$operation), 'notifications.lifecycle.'.$operation);
        }
        $this->assertSame([], $this->requests);
    }

    private function configureBinding(): void
    {
        $basePath = $this->app->basePath();
        $this->beforeApplicationDestroyed(fn () => $this->app->setBasePath($basePath));
        foreach (['NOTIFICATIONS_PLATFORM_URL', 'NOTIFICATIONS_PLATFORM_CREDENTIAL', 'EDUFY_WIRE_CONTRACTS',
            'NOTIFICATIONS_PLATFORM_ACK_DIRECTORY_ENABLED', 'NOTIFICATIONS_PLATFORM_ACK_DIRECTORY_URL', 'NOTIFICATIONS_PLATFORM_ACK_DIRECTORY_CREDENTIAL'] as $name) {
            $saved = getenv($name);
            $this->beforeApplicationDestroyed(static fn () => putenv($saved === false ? $name : $name.'='.$saved));
            putenv($name);
        }
        putenv('NOTIFICATIONS_PLATFORM_URL=https://legacy-platform.invalid');
        putenv('NOTIFICATIONS_PLATFORM_CREDENTIAL='.str_repeat('l', 40));
        putenv('EDUFY_WIRE_CONTRACTS='.dirname($basePath, 2).'/contracts');
        config(['notifications.lifecycle_school_directory' => require dirname(__DIR__, 4).'/config/lifecycle-school-directory.php']);
        config(['notifications.lifecycle_school_directory.enabled' => true,
            'notifications.lifecycle_school_directory.url' => 'https://ack-platform.invalid',
            'notifications.lifecycle_school_directory.credential.secret' => str_repeat('a', 40)]);
        $this->approval(null);
    }

    private function approval(?array $entry, array $other = []): void
    {
        $fixture = storage_path('ack-directory-fixture');
        $directory = $fixture.'/bootstrap/catalog';
        if (! is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        file_put_contents($directory.'/capabilities.json', json_encode(['capabilities' => $other + ($entry === null ? [] : [
            'notifications.platform.lifecycle_school_directory.read' => $entry,
        ])], JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
    }

    private function bindingRefuses(string $reason): void
    {
        $this->app->bind(WireClient::class, function (): never {
            $this->fail('Invalid opt-in must refuse before transport creation.');
        });
        $this->assertRefuses(fn () => $this->app->make(LifecycleSchoolDirectory::class), 'notifications.platform.lifecycle_school_directory.read', $reason);
    }

    private function assertRefuses(Closure $action, string $operation, ?string $reason = null): void
    {
        try {
            $action();
            $this->fail('An unapproved capability did not refuse: '.$operation);
        } catch (CapabilityUnavailable $error) {
            $this->assertSame($operation, $error->operation);
            if ($reason !== null) {
                $this->assertSame($reason, $error->reason);
            }
        }
    }

    private function transport(array $pages): void
    {
        $this->app->bind(WireClient::class, function ($app, array $parameters) use ($pages): WireClient {
            $this->assertSame('notifications', $parameters['endpoint']->caller);
            $this->assertSame('platform', $parameters['endpoint']->owner);
            $this->assertTrue($parameters['endpoint']->testing);

            return new WireClient($parameters['catalog'], $parameters['endpoint'], http: new Client([
                'handler' => function (RequestInterface $request) use ($pages): PromiseInterface {
                    $index = count($this->requests);
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $this->requests[] = ['path' => $request->getUri()->getPath(), 'body' => $body,
                        'host' => $request->getUri()->getHost(), 'authorization' => $request->getHeaderLine('Authorization')];
                    $this->assertArrayHasKey($index, $pages, 'Unexpected retry or fallback request.');
                    $reply = $pages[$index];
                    if ($reply instanceof Closure) {
                        $reply = $reply($body);
                    }

                    return Create::promiseFor($reply instanceof Response ? $reply : self::response($body, $reply));
                },
            ]));
        });
    }

    private function assertUnavailableBeforeAction(): void
    {
        $actedOn = [];
        try {
            foreach ($this->app->make(LifecycleSchoolDirectory::class)->schoolIds() as $id) {
                $actedOn[] = $id;
            }
            $this->fail('An incomplete ACK supplied schools for consumer actions.');
        } catch (CapabilityUnavailable $error) {
            $this->assertSame([], $actedOn);
            $this->assertSame('platform', $error->owner);
            $this->assertSame('notifications.platform.lifecycle_school_directory.read', $error->operation);
        }
    }

    private static function page(array $ids, ?int $next = null, int $total = 1): array
    {
        return ['acknowledgement_id' => self::ACK, 'version' => 1, 'total' => $total, 'school_ids' => $ids, 'next_offset' => $next];
    }

    private static function school(int $number): string
    {
        return sprintf('01920000-0000-7000-8000-%012x', $number);
    }

    private static function response(array $request, array $page): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $request['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $page],
        ], JSON_THROW_ON_ERROR));
    }
}
