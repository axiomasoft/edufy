<?php

declare(strict_types=1);

namespace Billing\Tests\Unit\Reservations;

use Billing\Application\Gate\CheckOverdueInvoices;
use Billing\Application\Ports\AdmissionMetrics;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Application\Reservations\SettleReservation;
use Billing\Contracts\CreditLedger;
use Billing\Presentation\Internal\ReservationHandlers;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\CallerIdentity;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

final class PaidDispatchTest extends TestCase
{
    private Container $previous;

    private mixed $facades;

    private HandlerRegistry $registry;

    private ContractCatalog $catalog;

    private ReservationHandlers $handlers;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $this->facades = Facade::getFacadeApplication();
        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new Repository);
        $capsule = new Manager($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstance('db');
        DB::statement('CREATE TABLE bil_reservation_routing (reservation_id TEXT PRIMARY KEY, caller_service TEXT,
            canonical_version TEXT, financial_owner TEXT, feature_key TEXT, rate_card_json TEXT,
            state TEXT, attempt TEXT, dispatch_fence INTEGER, state_version INTEGER)');
        DB::table('bil_reservation_routing')->insert([
            'reservation_id' => 'hold', 'caller_service' => 'ai', 'canonical_version' => 'v2', 'financial_owner' => 'tariffler',
            'feature_key' => 'ai.credits', 'rate_card_json' => '{"entry":{"provider":"text","model":"small"}}',
            'state' => 'held', 'dispatch_fence' => 7, 'state_version' => 2,
        ]);
        $this->handlers = new ReservationHandlers($this->createStub(TenantContext::class),
            new ReserveCredits(new CheckOverdueInvoices($this->createStub(SettingsPort::class)), $this->createStub(AdmissionMetrics::class)),
            new SettleReservation($this->createStub(CreditLedger::class)));
        $this->catalog = new ContractCatalog(dirname(__DIR__, 6).'/contracts');
        $this->registry = new HandlerRegistry($this->catalog, 'commerce');
        $this->handlers->bindV2($this->registry, $this->createStub(AtomicIdempotencyRegistry::class));
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance('db');
        Facade::setFacadeApplication($this->facades);
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    private function denied(string $name, array $payload): WireException
    {
        $op = 'commerce.reservations.'.$name;
        $request = new OperationRequest($this->catalog->operations('commerce')[$op],
            new CallerIdentity('ai', 'test', [$op]), 'operation', 'correlation', null, null,
            ['type' => 'platform', 'owner' => 'commerce', 'purpose' => 'reservations.'.$name, 'id' => null], null, null, $payload);
        try {
            if ($name === 'reserve') {
                $this->handlers->reserve($request);
            } else {
                $binding = $this->registry->authorizationBinding($request);
                self::assertSame('service:ai', $binding);
                $this->registry->prepareCommand($request, 'hash', $binding);
            }
            self::fail('Unexpected reservation admission');
        } catch (WireException $error) {
            return $error;
        }
    }

    public function test_dispatch_checks_the_owner_feature_card_and_caller_sku(): void
    {
        foreach ([
            [[], ['sku' => 'loqum.voice.live']],
            [['feature_key' => 'ai.voice'], []],
            [['rate_card_json' => '{"entry":{"provider":"loqum","model":"live"}}'], ['sku' => 'ai.text']],
        ] as [$changes, $payload]) {
            if ($changes !== []) {
                DB::table('bil_reservation_routing')->update(['feature_key' => 'ai.credits', ...$changes]);
            }
            $error = $this->denied('authorize_dispatch', $payload + ['reservation_id' => 'hold', 'state_version' => 2, 'fence' => 7]);
            self::assertSame(ErrorCode::Forbidden, $error->error);
            self::assertSame([['reason' => 'PAID_VOICE_DISABLED_V1']], $error->details);
        }
        self::assertSame('held', DB::table('bil_reservation_routing')->value('state'));
    }

    public function test_both_reserve_paths_reject_paid_voice_before_issuing_a_hold(): void
    {
        $v1 = $this->denied('reserve', ['purpose' => 'loqum.voice.live']);
        $v2 = $this->denied('reserve_v2', ['feature_key' => 'ai.credits', 'purpose' => 'ai.run.execution',
            'rate_card_snapshot_signed' => ['canonical_snapshot_json' => '{"entry":{"provider":"text","model":"loqum.live"}}']]);
        foreach ([$v1, $v2] as $error) {
            self::assertSame(ErrorCode::Forbidden, $error->error);
            self::assertSame([['reason' => 'PAID_VOICE_DISABLED_V1']], $error->details);
        }
    }

    public function test_dispatch_release_requires_a_signed_rejection_bound_to_the_exact_attempt(): void
    {
        DB::table('bil_reservation_routing')->update(['state' => 'dispatching', 'attempt' => 'exec:call:1']);
        $keys = sodium_crypto_sign_keypair();
        config(['edufy-billing-host.controllm.receipt_public_credential' => base64_encode(sodium_crypto_sign_publickey($keys))]);
        $prefix = 'edufy:policy_rejected:v1:';
        $signature = sodium_crypto_sign_detached(json_encode([$prefix, 'hold', 'exec:call:1', 7, 2]), sodium_crypto_sign_secretkey($keys));
        $payload = ['reservation_id' => 'hold', 'attempt' => 'exec:call:1', 'state_version' => 2,
            'fence' => 7, 'no_effect_ref' => $prefix.base64_encode($signature)];
        $evidence = new \ReflectionMethod(ReservationHandlers::class, 'policyEvidence');
        self::assertSame(hash('sha256', $signature), $evidence->invoke(null, DB::table('bil_reservation_routing')->first(), $payload));
        self::assertSame(ErrorCode::Forbidden, $this->denied('release_v2', ['no_effect_ref' => 'edufy:pre_dispatch_cancel:hold'] + $payload)->error);
        self::assertSame(ErrorCode::Conflict, $this->denied('release_v2', ['attempt' => 'other'] + $payload)->error);
        DB::table('bil_reservation_routing')->update(['dispatch_fence' => 8]);
        self::assertSame(ErrorCode::Forbidden, $this->denied('release_v2', ['fence' => 8] + $payload)->error);
    }
}
