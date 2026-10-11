<?php

declare(strict_types=1);

namespace Tests\Component;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Outbox\Relay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;

final class TransportRegistryTest extends ServiceTestCase
{
    public function test_required_transport_interfaces_resolve_under_the_runtime_login(): void
    {
        $this->assertInstanceOf(LocalEventRegistry::class, app(EventRegistry::class));
        $this->assertInstanceOf(Relay::class, app(Relay::class));
        $this->assertSame('notifications_runtime', DB::selectOne('SELECT session_user AS login')->login);
    }
}
