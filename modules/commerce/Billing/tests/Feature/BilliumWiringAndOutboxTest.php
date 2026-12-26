<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\BillingServiceProvider;
use Billing\Infrastructure\Billium\Runtime\EdufyFinancialAuthorityEvidence;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billium\Contracts\Contracts\SpecRevision;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Core\BilliumCoreServiceProvider;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\EventPublisher;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Internal\Runner\DatabaseOperationRunner;
use Billium\Core\Tests\Support\FixedSessionAdmission;
use Billium\Core\Tests\Support\SimulatedFinancialAuthorityEvidence;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Invoices\IssueInvoice;
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Platform\Contracts\Installation\Installation;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ScopeRequired;
use Tests\TestCase;

require_once __DIR__.'/BilliumSchemaGrantsAndRlsTest.php';

final class BilliumWiringAndOutboxTest extends TestCase
{
    public function test_production_boot_bindings_and_migration_custody(): void
    {
        foreach ([BilliumCoreServiceProvider::class, BillingServiceProvider::class] as $class) {
            self::assertNotEmpty($this->app->getProviders($class));
        }
        $options = BilliumOptions::fromArray(config('billium'));
        self::assertSame('standalone-billium', $options->modules->composition);
        self::assertEqualsCanonicalizing(['platform', 'ledger', 'usage', 'rating', 'schedule', 'documents', 'collection', 'execution'], $options->modules->enabled);
        self::assertSame('commerce', $options->schema);
        self::assertSame('2027-01', SpecRevision::CURRENT);
        self::assertSame(SpecRevision::CURRENT, config('edufy-billing-host.expected_spec_revision'));
        foreach (['commerce', 'commerce_maintenance'] as $name) {
            self::assertSame('commerce', DB::connection($name)->getConfig('search_path'));
        }
        $bindings = config('edufy-billing-host.bindings');
        foreach (['caller_context' => CallerContext::class, 'financial_session_admission' => FinancialSessionAdmission::class,
            'financial_session_authority_client' => FinancialSessionAuthorityClient::class,
            'financial_authority_evidence' => FinancialAuthorityEvidence::class, 'event_publisher' => EventPublisher::class] as $key => $contract) {
            self::assertArrayHasKey($key, $bindings);
            self::assertInstanceOf($bindings[$key], app($contract));
        }
        self::assertInstanceOf(DatabaseOperationRunner::class, app(OperationRunner::class));
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        foreach (app('migrator')->paths() as $path) {
            self::assertStringNotContainsString('billium', strtolower($path));
        }
        foreach (['billium:installation:init', 'billium:event-contracts:register', 'billium:outbox:relay'] as $name) {
            self::assertArrayHasKey($name, Artisan::all());
        }
    }

    public function test_caller_resolves_only_an_explicit_school_or_central_context(): void
    {
        $caller = app(CallerContext::class);
        config(['edufy-billing-host.financial_session_authority.actor_ref' => 'p51-worker',
            'edufy-billing-host.financial_session_authority.directory' => storage_path('p51-no-lease')]);
        $runtime = app(TenantRuntime::class);
        $school = '01920000-0000-7000-8000-000000000002';
        $profile = new ProfileRef('laravel-scoped', 1);
        $purpose = new Purpose('test:financial');
        self::assertSame('seller:school:'.$school, $runtime->run(Selection::tenant(new IsolationIdentity('school', $school), $profile),
            $purpose, fn () => $caller->current()->sellerRef));
        self::assertSame(config('edufy-billing-host.default_seller_ref'), $runtime->run(Selection::central($profile),
            $purpose, fn () => $caller->current()->sellerRef));
        self::assertSame('missing', app(TenantRuntime::class)->current()->kind);
        $this->expectException(ScopeRequired::class);
        $caller->current();
    }

    public function test_restored_financial_state_cannot_authorize_egress(): void
    {
        $directory = storage_path('p51-authority-'.bin2hex(random_bytes(4)));
        mkdir($directory, 0700);
        $key = bin2hex(random_bytes(32));
        $claims = ['installationRef' => 'inst', 'sellerRef' => 'seller:A', 'actorRef' => 'worker', 'environment' => 'test',
            'processRef' => 'process', 'ownerSessionRef' => 'owner', 'authorityEpoch' => 1, 'deploymentGeneration' => 1,
            'attachmentGeneration' => 1, 'nonce' => 'run-nonce', 'audience' => 'billium.financial_session.v1',
            'status' => 'active', 'issuedAt' => time(), 'expiresAt' => time() + 120, 'revokedNonces' => []];
        config(['edufy-billing-host.financial_session_authority.directory' => $directory,
            'edufy-billing-host.financial_session_authority.signing_key_secret' => 'key',
            'edufy-billing-host.financial_session_authority.process_ref' => 'process',
            'edufy-billing-host.financial_session_authority.owner_session_ref' => 'owner',
            'edufy-billing-host.financial_session_authority.authority_epoch' => 1,
            'edufy-billing-host.financial_session_authority.deployment_generation' => 1,
            'edufy-billing-host.financial_session_authority.attachment_generation' => 1]);
        try {
            foreach ([
                'missing key' => [],
                'stale deployment' => ['deploymentGeneration' => 2],
                'stale attachment' => ['attachmentGeneration' => 2],
                'foreign owner' => ['ownerSessionRef' => 'old-owner'],
                'revoked epoch' => ['authorityEpoch' => 2],
                'revoked nonce' => ['revokedNonces' => ['run-nonce']],
                'expired' => ['expiresAt' => time() - 1],
                'invalid signature' => [],
            ] as $reason => $overrides) {
                $payload = base64_encode(json_encode(array_replace($claims, $overrides), JSON_THROW_ON_ERROR));
                $signature = hash_hmac('sha256', $payload, $reason === 'invalid signature' ? 'other-key' : $key);
                file_put_contents($directory.'/financial-session.json', json_encode(compact('payload', 'signature'), JSON_THROW_ON_ERROR));
                if ($reason !== 'missing key') {
                    file_put_contents($directory.'/key', $key);
                }
                try {
                    app(EdufyFinancialAuthorityEvidence::class)
                        ->prepare('inst', 'seller:A', 'test', 'worker');
                    self::fail('Restored lease passed '.$reason);
                } catch (LogicException $e) {
                    self::assertStringContainsString('inancial', $e->getMessage());
                    self::assertNull(app(FinancialSessionAdmission::class)->currentToken('inst'));
                }
            }
        } finally {
            if (is_file($directory.'/key')) {
                unlink($directory.'/key');
            }
            unlink($directory.'/financial-session.json');
            rmdir($directory);
        }
    }

    public function test_root_commands_replay_and_relay_one_invoice(): void
    {
        BilliumPgFixture::install();
        // Use the pinned package's independent test issuer to adopt the fixture session.
        $support = InstalledVersions::getInstallPath('axiomasoft/billium-core').'/tests/Support';
        require_once $support.'/FixedSessionAdmission.php';
        require_once $support.'/SimulatedFinancialAuthorityEvidence.php';
        $installation = 'p51-'.bin2hex(random_bytes(8));
        config(['billium.installation_ref' => $installation]);
        self::assertSame(0, Artisan::call('billium:event-contracts:register', ['--database' => 'commerce_maintenance']));
        $seller = config('edufy-billing-host.default_seller_ref');
        $caller = new Caller($seller, 'test', $installation, 'operator');
        $this->app->instance(CallerContext::class, new readonly class($caller) implements CallerContext
        {
            public function __construct(private Caller $caller) {}

            public function current(): Caller
            {
                return $this->caller;
            }

            public function relayCaller(): Caller
            {
                return $this->caller;
            }
        });
        $tokens = new FixedSessionAdmission;
        $this->app->instance(FinancialSessionAdmission::class, $tokens);
        SimulatedFinancialAuthorityEvidence::reset();
        $issuer = SimulatedFinancialAuthorityEvidence::install($this->app);
        $api = app(Installation::class);
        $api->init($installation);
        $open = ['owner-1', 1, 1, 1, 'evidence:open'];
        $issuer->issueTransition('open', 'p51-open', $open);
        $api->openSession('p51-open', ...$open);
        $activate = [1, 'certificate:p51', 'admission:p51', 'evidence:activate'];
        $issuer->issueTransition('activate', 'p51-activate', $activate);
        $api->activateSession('p51-activate', ...$activate);
        $tokens->set(FixedSessionAdmission::token($installation, expiresIn: '+120 seconds'));
        SimulatedFinancialAuthorityEvidence::admitCurrent($this->app);

        $ledger = app(Ledger::class);
        $db = DB::connection('commerce');
        $account = new BillingAccountScope($seller, 'test', 'p51-account');
        $ref = 'p51-'.bin2hex(random_bytes(6));
        $record = new RecordObligation('record-'.$ref, $account, $ref, 'basis-'.$ref, 'customer', 'component',
            new Money(1000, Currency::of('RUB')), 'sha256:'.str_repeat('a', 64));
        try {
            $db->transaction(fn () => $ledger->recordObligation($record));
            self::fail('A nested root operation was admitted');
        } catch (LogicException $e) {
            self::assertStringContainsString('root-only', $e->getMessage());
        }
        self::assertSame(0, $db->transactionLevel());
        self::assertTrue($ledger->recordObligation($record)->accepted);
        self::assertSame(0, $db->transactionLevel());
        self::assertTrue($ledger->createInvoice(new CreateInvoice('create-'.$ref, $account, $ref, 'customer', [new InvoiceLineInput($ref)]))->accepted);
        self::assertSame(0, $db->transactionLevel());
        $issue = new IssueInvoice('issue-'.$ref, $account, $ref);
        self::assertTrue($ledger->issueInvoice($issue)->accepted);
        self::assertTrue($ledger->issueInvoice($issue)->replayed);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            self::assertSame(0, Artisan::call('billium:outbox:relay'));
        }
        self::assertSame(1, DB::connection('commerce_maintenance')->table('carrier_outbox')->where('name', 'billing.invoice.issued')
            ->where('payload->aggregateRef', $ref)->count());
    }
}
