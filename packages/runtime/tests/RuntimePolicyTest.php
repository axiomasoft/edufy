<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Runtime\Service;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class RuntimePolicyTest extends TestCase
{
    use BootsRuntimeApp {
        tearDown as private tearDownRuntimeApp;
    }

    protected function tearDown(): void
    {
        putenv('TRUSTED_PROXY');
        Request::setTrustedProxies([], 0);
        TrustProxies::flushState();
        if (method_exists(Schedule::class, 'alwaysOnOneServer')) {
            Schedule::alwaysOnOneServer(false);
        }
        $this->tearDownRuntimeApp();
    }

    private function boot(?array $allowlist = null): Application
    {
        $app = Service::configure(basePath: $this->base, id: 'policy_test')->create();
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($allowlist): void {
            $config = $app['config'];
            $config->set('cache.stores.array.serialize', true);
            if ($allowlist !== null) {
                $config->set('cache.serializable_classes', $allowlist);
            }
        });
        $app->make(HttpKernel::class)->bootstrap();

        return $app;
    }

    public function test_cache_serialization_blocks_unlisted_objects(): void
    {
        $app = $this->boot();
        $allowed = $app['config']->get('cache.serializable_classes');
        self::assertFalse($allowed);
        $cache = $app['cache']->store('array');
        self::assertTrue($cache->put('scalar', 'value'));
        self::assertTrue($cache->put('array', ['a' => 1]));
        self::assertSame('value', $cache->get('scalar'));
        self::assertSame(['a' => 1], $cache->get('array'));

        $value = new CachePolicyValue;
        $cache->put('object', $value);
        $payload = serialize($value);
        unset($value);
        CachePolicyValue::$wakeups = CachePolicyValue::$destructions = 0;

        $direct = unserialize($payload, ['allowed_classes' => $allowed]);
        $cached = $cache->get('object');
        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $direct);
        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $cached);
        unset($direct, $cached);
        self::assertSame(0, CachePolicyValue::$wakeups);
        self::assertSame(0, CachePolicyValue::$destructions);
    }

    public function test_explicit_cache_class_allowlist_is_preserved(): void
    {
        $allowlist = [\stdClass::class];
        $app = $this->boot($allowlist);
        self::assertSame($allowlist, $app['config']->get('cache.serializable_classes'));
        $cache = $app['cache']->store('array');
        $cache->put('object', (object) ['a' => 1]);
        self::assertInstanceOf(\stdClass::class, $cache->get('object'));
        self::assertSame(1, $cache->get('object')->a);
    }

    #[DataProvider('proxyRequests')]
    public function test_proxy_policy_in_http_kernel(string $policy, string $peer, string $forwarded, bool $secure, string $client): void
    {
        putenv('TRUSTED_PROXY='.$policy);
        $app = $this->boot();
        $app['router']->get('/proxy', static fn (Request $request): array => [
            'secure' => $request->isSecure(),
            'ip' => $request->ip(),
        ]);
        $request = Request::create('http://service.test/proxy', server: [
            'REMOTE_ADDR' => $peer,
            'HTTP_X_FORWARDED_FOR' => $forwarded,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        $response = $app->make(HttpKernel::class)->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['secure' => $secure, 'ip' => $client], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function proxyRequests(): array
    {
        return [
            'local proxy' => ['local', '172.18.0.5', '203.0.113.10', true, '203.0.113.10'],
            'public peer with spoofed headers' => ['local', '198.51.100.42', '10.0.0.1', false, '198.51.100.42'],
            'loopback with trust disabled' => ['none', '127.0.0.1', '203.0.113.10', false, '127.0.0.1'],
            'explicit CIDR list' => [' 192.0.2.0/24, , ::1 ', '192.0.2.2', '203.0.113.10', true, '203.0.113.10'],
            'catch-all tokens' => ['*, **, REMOTE_ADDR', '198.51.100.42', '10.0.0.1', false, '198.51.100.42'],
        ];
    }

    public function test_scheduled_commands_default_to_one_server(): void
    {
        $app = $this->boot();
        $schedule = $app->make(Schedule::class);
        $event = $schedule->command('runtime:metrics')->everyMinute();

        // Laravel applies its default when the scheduler enumerates the registered events.
        $app['events']->dispatch(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        self::assertSame([$event], $schedule->events());
        self::assertTrue($event->onOneServer);
    }
}

final class CachePolicyValue
{
    public static int $wakeups = 0;

    public static int $destructions = 0;

    public function __wakeup(): void
    {
        self::$wakeups++;
    }

    public function __destruct()
    {
        self::$destructions++;
    }
}
