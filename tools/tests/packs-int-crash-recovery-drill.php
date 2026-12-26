<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderUsage;
use App\Enums\Llm\OperationPurpose;
use App\Services\Llm\Providers\AgentHubReceiptPolicy;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Billing\Database\Seeders\TarifflerCatalogSeeder;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Billium\Fiscal\EdufyFiscalPolicySelector;
use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billing\Presentation\Http\PaymentWebhookController;
use Billing\Tests\Feature\BilliumPaymentAndFiscalExecutionTest;
use Billing\Tests\Feature\TarifflerP61Fixture;
use Billium\Execution\Contracts\AttemptWorker;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalOrchestrator;
use Billium\Execution\Enums\AttemptState;
use Billium\Execution\Enums\Fiscal\FiscalOperationKind;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\InitiatePayment;
use Commerz\Sales\Payments\Data\PaymentId;
use Commerz\Sales\Payments\Data\ReconcilePayment;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\IssueRefund;
use Commerz\Sales\Refunds\Data\ReconcileRefund;
use Commerz\Sales\Refunds\Data\RefundId;
use Commerz\Sales\Refunds\Enums\RefundStatus;
use Commerz\Sales\Refunds\Exceptions\RefundOutcomeUnknown;
use ControLLM\Contracts\Compat\Agelto\AgeltoPricingSnapshotV1Codec;
use ControLLM\Contracts\Compat\Agelto\AgeltoProviderUsageV1Codec;
use ControLLM\Contracts\Data\AttemptBinding;
use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Math\CanonicalJson;
use ControLLM\Contracts\Normalizers\AgentHubReceiptNormalizer;
use ControLLM\Tariffler\AiCreditsMeterDefinition;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Marketplace\Tests\Feature\CommerzBilliumTarifflerEndToEndTest;
use PHPUnit\Event\Facade;
use PHPUnit\TextUI\CliArguments\Builder;
use PHPUnit\TextUI\Configuration\Registry;
use PHPUnit\TextUI\XmlConfiguration\DefaultConfiguration;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

function demand(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function persist(string $file, string $bytes): void
{
    demand(file_put_contents($file, $bytes, LOCK_EX) === strlen($bytes), 'Could not persist '.basename($file));
}

function bootCommerce(string $root, string $run): void
{
    demand(preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run) === 1 && getenv('EDUFY_DB_DISPOSABLE') === '1',
        'The drill requires a disposable P9.4 run');
    foreach (['EDUFY_DB_HOST', 'EDUFY_DB_PORT', 'EDUFY_DB_ADMIN_USER', 'EDUFY_DB_ADMIN_PASSWORD'] as $key) {
        demand(is_string(getenv($key)) && getenv($key) !== '', "{$key} is required");
    }
    $host = getenv('EDUFY_DB_HOST');
    $port = getenv('EDUFY_DB_PORT');
    demand(! str_contains($host, ';') && ctype_digit($port), 'Invalid PostgreSQL endpoint');
    foreach ([
        'APP_ENV' => 'testing', 'EDUFY_TEST_APP' => $root.'/apps/commerce',
        'EDUFY_TEST_DATABASE' => 'guarded', 'DB_HOST' => $host, 'DB_PORT' => $port,
        'DB_USERNAME' => getenv('EDUFY_DB_ADMIN_USER'), 'DB_PASSWORD' => getenv('EDUFY_DB_ADMIN_PASSWORD'),
        'DB_DATABASE' => 'edufy_'.$run.'_test',
    ] as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    $db = EdufyTools\dbSettings();
    $postgres = EdufyTools\pdo($db, 'postgres');
    demand((int) $postgres->query('SHOW server_version_num')->fetchColumn() >= 190000, 'The drill requires PostgreSQL 19 or newer');
    $name = EdufyTools\databaseName();
    $marker = EdufyTools\databaseMarker($postgres, $name);
    if ($marker === null) {
        $quotedName = EdufyTools\quoteIdent($name);
        $postgres->exec('CREATE DATABASE '.$quotedName);
        $postgres->exec('COMMENT ON DATABASE '.$quotedName.' IS '.$postgres->quote(EdufyTools\marker()));
    } else {
        demand($marker === EdufyTools\marker(), "Database {$name} lacks this run's ownership marker");
    }

    $autoload = require $root.'/apps/commerce/vendor/autoload.php';
    // The standalone drill runs Laravel test fixture lifecycles, including PHPUnit's error handler at teardown.
    $emitter = Facade::emitter();
    Registry::init(
        (new Builder($emitter))->fromParameters(['phpunit']),
        DefaultConfiguration::create(), $emitter,
    );
    foreach (['Billing', 'Marketplace'] as $module) {
        $dir = $root.'/modules/commerce/'.$module;
        $manifest = json_decode(file_get_contents($dir.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['autoload-dev']['psr-4'] as $prefix => $source) {
            $autoload->addPsr4($prefix, $dir.'/'.$source);
        }
    }
    class_alias(ServiceTestCase::class, 'Tests\\TestCase');
    require $root.'/tools/testing/CanonicalReferenceDouble.php';
    ServiceTestCase::$setUpHooks[] = CanonicalReferenceDouble::setUpHook(...);
    $case = new class('p94') extends ServiceTestCase {};
    $case->createApplication();
}

/** Run code in a separate process with no inherited PostgreSQL sessions. */
function crashAfterEffect(Closure $work): int
{
    $connections = array_keys(DB::getConnections());
    foreach ($connections as $name) {
        // Keep the connection object shared by Billium's runner and stores, but close its PDO before fork.
        DB::disconnect($name);
    }
    $pid = pcntl_fork();
    demand($pid >= 0, 'Could not fork the crash worker');
    // Restore a process-local PDO resolver even for SDKs that call getPdo() before their first query.
    foreach ($connections as $name) {
        DB::reconnect($name);
    }
    if ($pid === 0) {
        try {
            $work();
            exit(74);
        } catch (Throwable $error) {
            fwrite(STDERR, 'Crash worker: '.$error->getMessage()."\n");
            exit(75);
        }
    }
    pcntl_waitpid($pid, $status);
    demand(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 73, 'Worker missed the post-effect crash point');

    return pcntl_wexitstatus($status);
}

/** Keep pricing and the simulated provider's terminal response in the real Agelto formats. */
function ageltoFixture(?string $archive): array
{
    $path = '/home/vostrikov/projects/agelto/agelto';
    $base = getenv('AGELTO_BASE_SHA');
    demand(is_string($base) && preg_match('/\A[0-9a-f]{40}\z/', $base) === 1, 'AGELTO_BASE_SHA is required');
    if ($archive === null) {
        $head = new Process(['git', '--no-optional-locks', '-C', $path, 'rev-parse', 'HEAD']);
        demand(trim($head->mustRun()->getOutput()) === $base, 'Agelto HEAD differs from preflight');
    } else {
        $zip = new ZipArchive;
        demand($zip->open($archive, ZipArchive::RDONLY) === true && $zip->getArchiveComment() === $base,
            'Agelto archive differs from preflight');
        $zip->close();
        $path = 'phar://'.realpath($archive);
    }
    spl_autoload_register(static function (string $class) use ($path): void {
        if (preg_match('/\AApp\\\\(?:Dto|Enums|Services)\\\\Llm\\\\/', $class) !== 1) {
            return;
        }
        $file = $path.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) {
            require $file;
        }
    }, prepend: true);
    $expires = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    $pricing = new PricingSnapshot('USD', 'v1', OperationPurpose::Generate, 10, 0, 0, false, 1_000_000,
        0, 0, 0, 0, 0, 0, 'p94-provider-cap', $expires);
    $usage = new ProviderUsage(11, 0, 0, 0, 0, false);
    $providerCost = $pricing->calculateActualCost($usage);
    $legacyPricing = AgeltoPricingSnapshotV1Codec::decode($pricing->json);
    $legacyUsage = AgeltoProviderUsageV1Codec::decode($usage->json());
    demand($legacyPricing->encode() === $pricing->json && $legacyUsage->encode() === $usage->json()
        && $legacyPricing->calculateActualCost($legacyUsage) === $providerCost, 'Agelto pricing or usage parity failed');
    $text = 'p94 verified terminal result';
    $raw = CanonicalJson::encode([
        'failover_policy' => 'none', 'result' => $text,
        'receipt' => CanonicalJson::encode([
            'status' => 'COMPLETED', 'cost_confirmed' => true, 'total_cost_usd' => $providerCost,
            'actual_account_id' => 'p94-account', 'billing_mode' => 'metered_api', 'reported_model' => 'gpt-4.1-mini',
            'usage' => ['input_tokens' => $usage->uncachedInput, 'cached_read_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0],
            'result_sha256' => hash('sha256', $text),
            'attempts' => [['attempt_id' => 'p94-remote-attempt', 'account_id' => 'p94-account',
                'cost_usd' => $providerCost, 'status' => 'COMPLETED']],
        ]),
    ]);

    return [$pricing, $usage, $raw, $providerCost];
}

function provisionQuota(TarifflerP61Fixture $fixture): array
{
    $fixture->delegated = false;
    $fixture->install();
    $school = new Ref('edufy', 'school', $fixture->school);
    // School-lesson queries for a student select the school's seller space.
    $space = (string) Str::uuid7();
    DB::table('trf_spaces')->insert([
        'id' => $space, 'seller_namespace' => $school->namespace, 'seller_type' => $school->type,
        'seller_external_id' => $school->externalId, 'environment' => 'test', 'namespace' => 'edufy', 'space_key' => 'p94',
    ]);
    config(['tariffler.space_id' => $space]);
    $subject = new Ref('edufy', 'student', $fixture->student);
    $evidence = new Ref('edufy', 'proof', 'p94-paid-approval');
    $agreement = new Ref('edufy', 'agreement', 'p94');
    $component = new Ref('edufy', 'component', 'p94');
    $price = new Ref('edufy', 'price', 'p94');
    $calendar = new FundingCalendar(new Ref('edufy', 'calendar', 'p94'), '1', 'UTC');
    $from = new DateTimeImmutable('-1 minute');
    $funding = app(ConfigureFunding::class);
    $definition = new AiCreditsMeterDefinition;
    $proof = $fixture->proof(ConfigureFunding::REGISTER_METER, 'ai.credits', 0,
        ConfigureFunding::meterInput($definition->version(), $definition));
    $registered = $funding->registerMeter($proof, $definition->version(), $definition);
    demand($registered->resultCode === CommandResultCode::Succeeded && $registered->resultRef !== null, 'Cannot register fixture meter');
    $meter = $registered->resultRef;
    $feature = (string) Str::uuid7();
    $template = DB::table('trf_features')->where(['space_id' => TarifflerCatalogSeeder::SPACE,
        'feature_key' => 'ai.credits', 'definition_version' => 1])->sole();
    DB::table('trf_features')->insert(['space_id' => $space, 'id' => $feature] + (array) $template);
    $plan = (string) Str::uuid7();
    DB::table('trf_plans')->insert(['space_id' => $space, 'id' => $plan, 'plan_key' => 'p94-postpaid',
        'family_key' => 'p94-postpaid', 'title' => 'P9.4 crash recovery fixture']);
    $catalog = app(CatalogStore::class);
    $version = $catalog->createDraft($space, $plan, 1, terms: ['ai.credits' => [
        'featureId' => $feature, 'ruleState' => RuleState::Unlimited,
        'meterPolicyRef' => new Ref('edufy', 'meter', $meter), 'schemaVersion' => '1',
        'params' => ['allowed_models' => ['gpt-4.1-mini'], 'rate_card_slug' => 'p94-postpaid', 'overage_ux_mode' => 'postpaid'],
    ]]);
    $publish = app(PublishPlanVersion::class);
    $revision = $catalog->version(DB::connection(), $space, $version)->draft_revision;
    $proof = $fixture->proof(PublishPlanVersion::ACTION, $version, $revision, $publish->input($space, $version));
    demand($publish->publish($space, $version, $revision, $proof->operationKey, $proof)->rejection === null, 'Cannot publish fixture tariff');
    $input = AssignPlan::input($version, $subject, $from, null, $evidence, 'school_lesson',
        fundingMode: FundingMode::SelfPay, agreement: $agreement, agreementRevision: '1',
        component: $component, includedBasis: $school, overageBasis: $school, payer: $school);
    $proof = $fixture->proof(AssignPlan::ACTION, (string) Str::uuid7(), 0, $input);
    $assignment = app(AssignPlan::class)->assign($space, $proof->resource, $version, $subject, $from, null, 0,
        $proof->operationKey, $proof, $evidence, 'school_lesson', fundingMode: FundingMode::SelfPay,
        agreement: $agreement, agreementRevision: '1', component: $component, includedBasis: $school,
        overageBasis: $school, payer: $school);
    demand($assignment->rejection === null, 'Cannot assign the fixture tariff');
    $pool = $fixture->grant($school, 'ai.credits', '50');
    demand($assignment->resultRef !== null, 'Fixture tariff assignment returned no id');
    $args = [$assignment->resultRef, $school, 'direct', $subject, $meter, $pool, $from];
    $bound = $funding->bindPool($fixture->proof(ConfigureFunding::BIND_POOL, 'p94-binding', 0, ConfigureFunding::bindingInput(...$args)), 0, ...$args);
    demand($bound->resultCode === CommandResultCode::Succeeded, 'Cannot bind included fixture funding');
    $args = ['p94-bucket', $school, $school, $school, $agreement, '1', $component, $meter, 'credit', '1000',
        $calendar, 'postpaid', $evidence, hash('sha256', $evidence->key()), $from, null, $price, 'p94-v1'];
    $consent = $funding->setConsent($fixture->proof(ConfigureFunding::SET_CONSENT, 'p94-consent', 0,
        ConfigureFunding::consentInput(...$args)), 0, ...$args);
    demand($consent->resultCode === CommandResultCode::Succeeded, 'Cannot establish postpaid consent');
    $window = (string) Str::uuid7();
    // capture_v2 settles a synchronous signed receipt. A partitioned feed window
    // requires an additional supplier sequence that this operation does not carry.
    DB::table('trf_stream_windows')->insert([
        'space_id' => $space, 'id' => $window, 'export_partition' => $window, 'period_ref' => $window,
        'starts_at' => $from, 'ends_at' => new DateTimeImmutable('+1 hour'),
        'basis_refs' => Tariffler\Core\Data\CanonicalJson::encode([$school]),
    ]);
    app()->instance(BillingRouteSupport::class, new readonly class($school, $meter, $price) implements BillingRouteSupport
    {
        public function __construct(private Ref $basis, private string $meter, private Ref $price) {}

        public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
        {
            demand(DB::transactionLevel() === 0, 'Commercial route qualification attempted inside a transaction');

            return $basis->key() === $this->basis->key() && $meter === $this->meter && $unit === 'credit'
                && $priceRef->key() === $this->price->key()
                ? new BillingRouteProof('p94-v1', new DateTimeImmutable('+1 hour'), ['mappingRef' => 'p94:'.$this->basis->externalId]) : null;
        }
    });
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create([
        'holder_type' => 'org_schools', 'holder_id' => $fixture->school,
    ]));

    demand(app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY) === 0,
        'Expected a caught-up authority feed before paid usage');
    $decision = app(DecideAccess::class)->decide($fixture->query('school_lesson', 'student', $fixture->student));
    demand($decision->outcome === DecisionOutcome::Allow && $decision->assignmentId === $assignment->resultRef,
        'Fixture tariff is unavailable: '.$decision->reason->value);

    return [$pool, $space];
}

function signedPricing(array $signed, PricingSnapshot $legacy, string $public, string $private): array
{
    $card = CanonicalJson::decodeObject($signed['canonical_snapshot_json']);
    $card['slug'] = 'p94-postpaid';
    $card['bound_evidence'] = 'agelto:'.hash('sha256', $legacy->json);
    $card['currency'] = $legacy->currency;
    $card['entry']['provider'] = 'agenthub';
    $card['entry']['input_per_million_micros'] = $legacy->inputPerMillion;
    $card['entry']['output_per_million_micros'] = 0;
    $card['entry']['reasoning_per_million_micros'] = 0;
    $card['credit_policy']['markup_bps'] = 0;
    $card['valid_from'] = $signed['issued_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
    $card['valid_until'] = $signed['valid_until'] = $legacy->validUntil;
    $json = $signed['canonical_snapshot_json'] = CanonicalJson::encode($card);
    $hash = $signed['snapshot_sha256'] = hash('sha256', $json);
    $transcript = implode("\n", ['controllm.rate_card_snapshot.v1', $signed['issuer_id'], $signed['issuer_key_id'],
        $signed['issued_at'], $signed['valid_until'], $hash, $json]);
    $signed['signature_base64'] = base64_encode(sodium_crypto_sign_detached($transcript, $private));
    config(['edufy-billing-host.controllm.issuers' => [$signed['issuer_id'] => [$signed['issuer_key_id'] => base64_encode($public)]]]);

    return [$signed, CanonicalJson::sha256($card['credit_policy'])];
}

function wireEvidence(string $root, string $scratch, ?string $ageltoArchive): array
{
    [$pricing, $usage, $providerReply, $cost] = ageltoFixture($ageltoArchive);
    $fixture = new TarifflerP61Fixture;
    [$pool, $space] = provisionQuota($fixture);
    $vectorDoc = json_decode(file_get_contents($root.'/plan/packs-int/examples/contracts/commerce_reservations_v2.json'), true, flags: JSON_THROW_ON_ERROR);
    $vectors = array_column($vectorDoc['operations'], 'examples', 'id');
    $token = bin2hex(random_bytes(32));
    config([
        'commerce.wire.credentials' => [['caller' => 'ai', 'sha256' => hash('sha256', $token), 'testing' => true, 'operations' => array_keys($vectors)]],
        'tariffler.cutover.default_mode' => 'tariffler',
    ]);
    $keys = sodium_crypto_sign_keypair();
    $private = sodium_crypto_sign_secretkey($keys);
    $public = sodium_crypto_sign_publickey($keys);
    config(['edufy-billing-host.controllm.receipt_public_credential' => base64_encode($public)]);
    $http = new Client(['handler' => static function (RequestInterface $request) {
        $headers = array_map(static fn (array $values): string => implode(', ', $values), $request->getHeaders());
        $response = app(WireKernel::class)->handle($request->getMethod(), $request->getUri()->getPath(), array_change_key_case($headers), (string) $request->getBody());

        return Create::promiseFor(new Response($response->status, $response->headers + ['Content-Type' => 'application/json'], $response->json()));
    }]);
    $client = new WireClient(new ContractCatalog($root.'/contracts'), new OwnerEndpoint('ai', 'commerce', 'https://commerce.test', $token), http: $http);
    $call = static function (string $verb, array $payload, ?string $operation = null) use ($client, $vectors): WireResult {
        $op = 'commerce.reservations.'.$verb;
        $ctx = new CallContext($operation ?? CallContext::uuid(), CallContext::uuid(), $vectors[$op]['request']['scope']);
        $reply = $client->call($op, $payload, $ctx);
        demand($reply->ok(), "Wire {$op} failed: ".json_encode([$reply->httpStatus, $reply->error, $reply->details], JSON_THROW_ON_ERROR));

        return $reply;
    };
    $reserve = $vectors['commerce.reservations.reserve_v2']['request']['payload'];
    [$reserve['rate_card_snapshot_signed'], $reserve['credit_policy_digest']] = signedPricing($reserve['rate_card_snapshot_signed'], $pricing, $public, $private);
    $reserve = array_replace($reserve, [
        'external_reserve_key' => 'p94:reserve:'.Str::uuid7(), 'account_ref' => 'school:'.$fixture->school,
        'actor_ref' => 'user:'.$fixture->actor, 'beneficiary_ref' => 'student:'.$fixture->student,
        'amount' => ['minor_units' => '100', 'unit' => 'credit'],
        'upper_bounds' => array_replace(array_fill_keys(array_keys($reserve['upper_bounds']), 0), ['uncached_input_tokens' => 10]),
    ]);
    $held = $call('reserve_v2', $reserve)->data['result'];
    demand($held['state'] === 'held' && $held['fence'] === 1, 'Reservation did not start at fence 1');
    $id = $held['reservation_id'];
    $attempt = 'p94:provider:'.$id;
    $dispatch = ['reservation_id' => $id, 'state_version' => $held['state_version'], 'fence' => $held['fence'], 'attempt' => $attempt];
    $op = CallContext::uuid();

    // The upstream authorization has committed. The simulated provider stores the effect durably
    // and the consumer process dies before it commits the corresponding receipt.
    $remote = $scratch.'/agenthub-effect.json';
    $local = $scratch.'/consumer-receipt.json';
    $apply = static function (WireResult $authorization) use ($remote, $providerReply): void {
        if ($authorization->replayed) {
            return;
        }
        demand(! is_file($remote), 'Duplicate AgentHub egress');
        persist($remote, $providerReply);
    };
    $crashExit = crashAfterEffect(static function () use ($call, $dispatch, $op, $apply, $id, $local): void {
        $authorization = $call('authorize_dispatch', $dispatch, $op);
        demand($authorization->data['result']['dispatch_authorized'] === true && ! $authorization->replayed, 'Fresh dispatch was not authorized');
        DB::beginTransaction();
        DB::table('bil_reservation_routing')->where('reservation_id', $id)->update(['state' => 'pending_reconciliation']);
        $apply($authorization);
        demand(! is_file($local), 'Consumer already processed the provider effect');
        exit(73);
    });
    demand(! is_file($local) && is_file($remote)
        && DB::table('bil_reservation_routing')->where('reservation_id', $id)->soleValue('state') === 'dispatching',
        'Consumer transaction did not roll back after the external effect');
    app()->forgetInstance(WireKernel::class);
    $replay = $call('authorize_dispatch', $dispatch, $op);
    demand($replay->replayed && $replay->data['result']['dispatch_authorized'] === true, 'WireResult did not record the replay');
    $apply($replay);
    $fence = $replay->data['result']['fence'];
    $version = $replay->data['result']['state_version'];
    $wait = (new DateTimeImmutable($replay->data['result']['lease_expires_at']))->getTimestamp() - time() + 1;
    if ($wait > 0) {
        sleep($wait);
    }
    $pending = $call('status_v2', ['reservation_id' => $id])->data['result'];
    demand($pending['state'] === 'pending_reconciliation', 'Commerce released an unconfirmed provider effect');
    $sweep = app(DispatchReservation::class)->escalateExpiredDispatch($space, $id, $version, $fence, ReservationState::Dispatching);
    demand($sweep->state === ReservationState::PendingReconciliation, 'Tariffler did not retain the uncertain hold');
    // The dispatch lease lasts 60 seconds, as long as the authority heartbeat is valid.
    demand(app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY) === 0,
        'Expected a caught-up authority feed before receipt settlement');

    $raw = file_get_contents($remote);
    $assessed = (new AgentHubReceiptPolicy)->assess(OperationPurpose::Generate, 200, $raw);
    $binding = new AttemptBinding(physicalCallId: $id, logicalRequestId: $op, reservationId: $id, dispatchFence: $fence);
    $normalized = (new AgentHubReceiptNormalizer)->assess(200, $raw, new ModelSpec('agenthub', 'gpt-4.1-mini'), 'generate', $binding);
    demand($assessed->outcome->value === 'success' && $normalized->outcome->value === 'success'
        && $assessed->usage?->json() === $usage->json() && $normalized->confirmedProviderCostAmount === $cost
        && $normalized->usage?->uncachedInputTokens === $usage->uncachedInput && $assessed->cost === $cost
        && $normalized->evidenceSha256 === hash('sha256', $raw),
        'Late AgentHub receipt did not verify against both implementations');

    $capture = $vectors['commerce.reservations.capture_v2']['request']['payload'];
    $breakdown = array_replace(array_fill_keys(array_keys($capture['confirmed_breakdown']), 0), ['uncached_input_tokens' => $usage->uncachedInput]);
    $receipt = ['provider_receipt_ref' => 'agenthub:'.$attempt, 'raw_receipt_sha256' => hash('sha256', $raw),
        'usage_digest' => CanonicalJson::sha256($breakdown), 'provider_attempt_id' => $attempt];
    $receipt['attestation_signature'] = base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode([
        'controllm.provider_receipt.v1', $receipt['provider_receipt_ref'], $receipt['raw_receipt_sha256'],
        $receipt['usage_digest'], $attempt, $id, $fence,
    ]), $private));
    $confirmed = ['reservation_id' => $id, 'fence' => $fence, 'attempt' => $attempt,
        'provider_receipt_proof' => $receipt, 'confirmed_breakdown' => $breakdown];
    $capture = array_replace($capture, $confirmed, ['external_capture_key' => 'p94:capture:'.$id,
        'actual_credits_minor' => '100', 'overdraft_allowed' => true, 'overdraft_follows' => true, 'state_version' => $version]);
    $captured = $call('capture_v2', $capture)->data['result'];
    demand($captured['state'] === 'captured_for_overdraft', 'Confirmed receipt did not capture the original hold');
    $overdraft = array_replace($vectors['commerce.reservations.record_overdraft_v2']['request']['payload'], $confirmed, [
        'overdraft_key' => 'p94:overdraft:'.$id, 'overdraft_credits_minor' => '10',
        'actual_total_credits_minor' => '110', 'state_version' => $captured['state_version'],
    ]);
    $settleId = CallContext::uuid();
    $settled = $call('record_overdraft_v2', $overdraft, $settleId)->data['result'];
    demand($settled['state'] === 'reconciled_overdraft' && $settled['settled_credits_minor'] === '110', 'Wrong reconciled credit total');
    persist($local, CanonicalJson::encode($receipt));
    $balance = static fn (): array => [
        (string) DB::table('trf_pool_balances')->where('pool_id', $pool)->soleValue('used'),
        (string) DB::table('trf_consent_windows')->where('bucket_key', 'p94-bucket')->sum('used'),
    ];
    demand($balance() === ['50', '60'], 'Wrong included/postpaid debit split');
    $again = $call('record_overdraft_v2', $overdraft, $settleId);
    demand($again->replayed && CanonicalJson::encode($again->data['result']) === CanonicalJson::encode($settled) && $balance() === ['50', '60'],
        'Replay duplicated a debit');
    $exported = DB::table('trf_outbox')->where('space_id', $space)->orderBy('out_seq')->pluck('quantity')->all();
    demand(array_map('strval', $exported) === ['50', '10'], 'Capture and overdraft must each export one billable line');

    return [
        'reservation_id' => $id, 'initial_fence' => $held['fence'], 'dispatch_fence' => $fence,
        'worker_exit' => $crashExit, 'dispatch_replayed' => $replay->replayed, 'provider_effects' => count(glob($remote)),
        'pending_state' => $pending['state'], 'final_state' => $settled['state'], 'settled_credits_minor' => $settled['settled_credits_minor'],
        'used_credits_by_funding' => $balance(), 'pricing_sha256' => hash('sha256', $pricing->json),
        'provider_receipt_sha256' => $receipt['raw_receipt_sha256'], 'provider_cost' => $cost, 'settlement_replayed' => $again->replayed,
    ];
}

function billiumEvidence(string $scratch): array
{
    $test = new BilliumPaymentAndFiscalExecutionTest('test_e2e13_timeout_and_404_then_repeated_webhook_settles_once');
    (new ReflectionMethod($test, 'setUp'))->invoke($test);
    try {
        [$binding, $attempt] = (new ReflectionMethod($test, 'admit'))->invoke($test, 'yookassa', 'card');
        $scope = $binding->scope;
        $fiscal = app(FiscalOrchestrator::class);
        app(EdufyFiscalPolicySelector::class)->configure(
            $fiscal, $scope, 'standalone-billium', FiscalOperationKind::Charge, 'b2c', 'card',
        );
        $remote = $scratch.'/yookassa-payment.json';
        Http::fake(static function ($request) use ($remote) {
            if ($request->method() === 'POST') {
                demand(! is_file($remote) && $request->header('Idempotence-Key') === ['p53-payment'],
                    'Unexpected or duplicated YooKassa submit');
                $object = ['id' => 'p94-payment', 'metadata' => $request['metadata'], 'status' => 'succeeded',
                    'test' => true, 'recipient' => ['account_id' => 'shop'], 'amount' => $request['amount']];
                persist($remote, CanonicalJson::encode($object));
                exit(73);
            }
            if (str_contains($request->url(), '/receipts')) {
                return Http::response(['items' => [[
                    'id' => 'p94-fiscal', 'type' => 'payment', 'payment_id' => 'p94-payment',
                    'status' => 'succeeded', 'fiscal_document_number' => '321',
                ]]]);
            }

            return Http::response(json_decode(file_get_contents($remote), true, flags: JSON_THROW_ON_ERROR));
        });
        $crashed = crashAfterEffect(static fn () => app(TenantRuntime::class)->run(
            EdufyExecutionReadiness::sellerSelection($scope->sellerRef),
            new Purpose('billing:dispatch'),
            static fn () => app(AttemptWorker::class)
                ->dispatch($scope, $attempt->attemptRef, 'sender', new DateTimeImmutable('+1 minute'))->orThrow(),
        ));
        $store = app(ExecutionStore::class);
        demand(is_file($remote) && $store->attempt($scope, $attempt->attemptRef)->state !== AttemptState::Succeeded,
            'Billium completed locally before the injected crash');
        Storage::fake('local');
        $raw = CanonicalJson::encode(['type' => 'notification', 'event' => 'payment.succeeded',
            'object' => json_decode(file_get_contents($remote), true, flags: JSON_THROW_ON_ERROR)]);
        foreach ([false, true] as $duplicate) {
            $request = Request::create('/billing/webhooks/yookassa', 'POST', server: [
                'REMOTE_ADDR' => '185.71.76.1', 'CONTENT_TYPE' => 'application/json',
            ], content: $raw);
            $response = app(PaymentWebhookController::class)($request, 'yookassa');
            demand($response->getStatusCode() === 200 && $response->getData(true)['duplicate'] === $duplicate,
                'CallbackCustody did not recover and deduplicate the YooKassa effect');
        }
        demand($store->attempt($scope, $attempt->attemptRef)->state === AttemptState::Succeeded,
            'Recovered Billium attempt did not succeed');
        (new ReflectionMethod($test, 'assertInvoiceSettledOnce'))->invoke($test);
        $intents = $fiscal->intentsForRoot($scope, 'pay');
        demand(count($intents) === 1, 'Expected one Billium fiscal finalization intent');

        return ['attempt' => $attempt->attemptRef, 'worker_exit' => $crashed, 'provider_effects' => count(glob($remote)),
            'callback_sha256' => hash('sha256', $raw), 'fiscal_intents' => count($intents)];
    } finally {
        (new ReflectionMethod($test, 'tearDown'))->invoke($test);
    }
}

function commerzEvidence(string $scratch): array
{
    $test = new CommerzBilliumTarifflerEndToEndTest('test_e2e_08_group_recovery_physical_dispatch_and_immutable_credit_expiry');
    (new ReflectionMethod($test, 'setUp'))->invoke($test);
    try {
        (new ReflectionMethod($test, 'creditNotes'))->invoke($test, 1);
        $item = (new ReflectionMethod($test, 'item'))->invoke($test);
        $cart = (new ReflectionMethod($test, 'cart'))->invoke($test, [$item]);
        $order = app(Checkout::class)->place($cart);
        $processor = (new ReflectionProperty($test, 'processor'))->getValue($test);
        $charge = $scratch.'/commerz-charge.json';
        $refund = $scratch.'/commerz-refund.json';
        // The host port substitutes a durable PSP with no network access. The Commerz gateway,
        // allocation, refund freeze, reconciliation and Billium credit-note finalizer are real.
        $paymentPort = new class($processor, $charge, $refund) implements BillingPaymentPort
        {
            public function __construct(
                private BillingPaymentPort $fixture,
                private string $charge,
                private string $refund,
            ) {}

            public function initiateAcquiringPayment(CheckoutPaymentRequest $request): CheckoutPaymentStatus
            {
                demand(! is_file($this->charge), 'Duplicate Commerz PSP charge');
                $result = $this->fixture->initiateAcquiringPayment($request);
                persist($this->charge, CanonicalJson::encode(get_object_vars($result) + ['reference' => $request->paymentReference]));
                exit(73);
            }

            public function findPaymentByReference(string $reference): ?CheckoutPaymentStatus
            {
                if (! is_file($this->charge)) {
                    return null;
                }
                $stored = json_decode(file_get_contents($this->charge), true, flags: JSON_THROW_ON_ERROR);
                if ($stored['reference'] !== $reference) {
                    return null;
                }
                unset($stored['reference']);

                return new CheckoutPaymentStatus(...$stored);
            }

            public function issueB2bInvoice(CheckoutPaymentRequest $request): CheckoutPaymentStatus
            {
                throw new LogicException('Unexpected invoice route');
            }

            public function initiateRefund(CheckoutRefundRequest $request): CheckoutRefundStatus
            {
                $binding = DB::table('mkt_payment_refund_bindings')->where('refund_reference', $request->refundReference)->sole();
                demand(DB::transactionLevel() === 0 && $binding->state === 'frozen_pending_submit'
                    && $binding->freeze_token === $request->freezeToken && ! is_file($this->refund),
                    'Refund reached PSP without a durable freeze or reached it twice');
                $remote = new Process([PHP_BINARY, '-r',
                    'exit(file_put_contents($argv[1], $argv[2], LOCK_EX) === strlen($argv[2]) ? 73 : 75);',
                    $this->refund, $request->refundReference]);
                demand($remote->run() === 73 && file_get_contents($this->refund) === $request->refundReference,
                    'Refund worker missed the post-PSP crash point');
                throw new RuntimeException('PSP accepted the refund but its reply was lost');
            }

            public function findRefundByReference(string $reference): ?CheckoutRefundStatus
            {
                if (! is_file($this->refund) || file_get_contents($this->refund) !== $reference) {
                    return null;
                }

                return new CheckoutRefundStatus('succeeded', $reference);
            }
        };
        app()->instance(BillingPaymentPort::class, $paymentPort);
        $payments = app(Payments::class);
        $orderId = $order->id->value;
        $crashed = crashAfterEffect(static fn () => $payments->initiate(
            new InitiatePayment($order->id, 'billium_acquiring'),
        ));
        $payment = DB::table('cmz_payments')->where('order_id', $orderId)->sole();
        demand(is_file($charge) && $payment->status !== 'captured', 'Commerz committed before the crash');
        $paymentId = new PaymentId($payment->id);
        // Reconciliation only claims an initiating attempt after expiry of the interrupted worker's lease.
        DB::table('cmz_payments')->where('id', $payment->id)->update(['claimed_at' => now()->subHour()]);
        $reconcile = new ReconcilePayment($paymentId);
        $paid = $payments->reconcile($reconcile);
        demand($paid->status->value === 'captured' && $payments->reconcile($reconcile)->status === $paid->status,
            'Gateway find() did not recover the captured payment');
        $allocations = DB::table('mkt_payment_group_allocations')->where('order_id', $orderId)->get();
        demand($allocations->count() === 1 && $allocations[0]->state === 'captured', 'Expected one captured payment allocation');
        $deliver = new ReflectionMethod($test, 'deliver');
        $deliver->invoke($test, 'sales.payment_state_changed', 'order:'.$orderId, 2);
        $refunds = app(Refunds::class);
        try {
            $refunds->issue(new IssueRefund($order->id, $order->total));
            throw new RuntimeException('Lost refund reply was treated as conclusive');
        } catch (RefundOutcomeUnknown $unknown) {
            $refundId = new RefundId($unknown->refund);
        }
        $binding = DB::table('mkt_payment_refund_bindings')->where('refund_reference', 'refund:'.$refundId->value);
        $grantId = DB::table('mkt_order_line_fulfillments')->where('order_id', $orderId)->soleValue('downstream_ref');
        $grant = DB::table('trf_grants')->where('id', $grantId);
        demand($binding->soleValue('state') === 'frozen_pending_submit' && bccomp($grant->soleValue('frozen'), '0', 0) > 0,
            'Unknown PSP result released the frozen grant');
        $recover = new ReconcileRefund($refundId);
        demand($refunds->reconcile($recover)->status === RefundStatus::Succeeded,
            'Gateway findRefund() did not recover the PSP refund');
        $deliver->invoke($test, 'sales.refund_succeeded', 'order:'.$orderId, 2);
        demand($binding->soleValue('state') === 'settled' && $grant->soleValue('frozen') === '0',
            'Refund finalization did not settle its exact pre-PSP freeze');
        $finalization = DB::table('cmz_order_events')->where(['order_id' => $orderId, 'type' => 'refund_status_changed'])
            ->whereRaw("data->>'to' = 'succeeded'")->count();
        demand($finalization === 1, 'Refund finalized more than once or never finalized');

        return ['order' => $orderId, 'payment_worker_exit' => $crashed, 'allocations' => $allocations->count(),
            'refund' => $refundId->value, 'refund_finalizations' => $finalization, 'charge_effects' => count(glob($charge)),
            'refund_effects' => count(glob($refund))];
    } finally {
        (new ReflectionMethod($test, 'tearDown'))->invoke($test);
    }
}

try {
    $options = getopt('', ['out:', 'agelto-archive:'], $rest);
    demand($rest === $argc && is_string($options['out'] ?? null) && $options['out'] !== '',
        'Usage: --out=<file> [--agelto-archive=<git archive zip>]');
    $root = dirname(__DIR__, 2);
    $scratch = sys_get_temp_dir().'/p94-finance-'.bin2hex(random_bytes(12));
    demand(mkdir($scratch, 0700), 'Cannot create drill storage');
    $ownerPid = getmypid();
    register_shutdown_function(static function () use ($scratch, $ownerPid): void {
        if (getmypid() === $ownerPid) {
            foreach (glob($scratch.'/*') as $file) {
                unlink($file);
            }
            rmdir($scratch);
        }
    });
    require_once $root.'/tools/bin/test';
    $storage = EdufyTools\createStorageUntimed($root.'/apps/commerce');
    try {
        bootCommerce($root, (string) getenv('TEST_RUN_ID'));
        require_once $root.'/modules/commerce/Billing/tests/Feature/TarifflerCatalogAndAuthorityTest.php';
        require_once $root.'/modules/commerce/Billing/tests/Feature/BilliumPaymentAndFiscalExecutionTest.php';
        require_once $root.'/modules/commerce/Marketplace/tests/Feature/CommerzBilliumTarifflerEndToEndTest.php';
        $wire = wireEvidence($root, $scratch, $options['agelto-archive'] ?? null);
        $billium = billiumEvidence($scratch);
        $commerz = commerzEvidence($scratch);
    } finally {
        EdufyTools\removeStorageUntimed($storage);
    }
    persist($options['out'], json_encode([
        'ok' => true, 'agelto_parity' => true, 'tariffler_replay_zero_double_debit' => true, 'billium_unknown_recovered' => true,
        'test_run_id' => getenv('TEST_RUN_ID'), 'wire_and_tariffler' => $wire, 'billium' => $billium, 'commerz' => $commerz,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Crash recovery drill: '.$error->getMessage()."\n");
    exit(1);
}
