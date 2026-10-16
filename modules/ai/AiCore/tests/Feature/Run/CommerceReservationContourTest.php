<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

afterEach(function (): void {
    $this->owners?->stop();
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

it('reserves and captures the logical school holder through the real Commerce HTTP app and runtime LOGIN', function (): void {
    AiPolicy::forPlatform();
    $this->owners = new OwnerApplications;
    $school = (string) Str::uuid7();
    $seed = $this->owners->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php', ['action' => 'seed', 'school' => $school]);
    expect($seed['login'])->toBe('commerce_runtime');
    OwnerRuntimeFixture::connect();
    $secret = bin2hex(random_bytes(24));
    $url = $this->owners->serve('commerce', [['caller' => 'ai', 'sha256' => hash('sha256', $secret), 'testing' => true,
        'operations' => ['commerce.reservations.reserve', 'commerce.reservations.capture', 'commerce.reservations.status']]]);
    $catalog = new ContractCatalog(dirname(__DIR__, 6).'/contracts');
    $port = new HttpCommerceReservations(new WireClient($catalog, new OwnerEndpoint('ai', 'commerce', $url, $secret, testing: true)));
    $operation = (string) Str::uuid7();
    app()->instance(CommerceReservations::class, $port);
    $intent = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(RunIntentGate::class)->admit($school, 'lesson_summary', '2.0000', $operation));
    expect($intent->state)->toBe('reserved');
    $first = $port->reserve($operation, 'school:'.$school, 20000, 'ai.run:lesson_summary', ReserveRunIntent::LEASE_SECONDS);
    expect($first->outcome)->toBe('reserved')->and(Str::isUuid($first->reservationId))->toBeTrue()
        ->and($port->reserve($operation, 'school:'.$school, 20000, 'ai.run:lesson_summary', ReserveRunIntent::LEASE_SECONDS)->reservationId)->toBe($first->reservationId)
        ->and($port->reserve($operation, 'school:'.$school, 30000, 'ai.run', 300)->outcome)->toBe('rejected')
        ->and($port->reserve((string) Str::uuid7(), 'school:'.Str::uuid7(), 1, 'ai.run', 300)->outcome)->toBe('rejected');
    $capture = (string) Str::uuid7();
    expect($port->capture($capture, $first->reservationId, 20000)->outcome)->toBe('captured')
        ->and($port->capture($capture, $first->reservationId, 20000)->outcome)->toBe('captured');
    $stored = $this->owners->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php', ['action' => 'inspect', 'account' => $seed['account']]);
    expect($stored)->toBe(['balance' => '8.0000', 'reservations' => 1, 'captures' => 1]);
});
