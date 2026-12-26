<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Database\Seeders\BilliumDocumentProfilesSeeder;
use Billing\Domain\Tax\StatutoryRetentionCalculator;
use Billing\Infrastructure\Billium\Documents\DocumentRenderBindingStore;
use Billing\Infrastructure\Billium\Documents\EdufyEdoDocumentDelivery;
use Billing\Infrastructure\Billium\Documents\VaulterDocumentStorage;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\EventPublisher;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Tests\Support\FixedSessionAdmission;
use Billium\Core\Tests\Support\SimulatedFinancialAuthorityEvidence;
use Billium\Documents\Contracts\DocumentFinalizationService;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentRenderService;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Documents\Contracts\LegalDocumentIssuer;
use Billium\Documents\Data\CreateDocumentDraft;
use Billium\Documents\Data\DocumentLineBasis;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\IssueClosingDocument;
use Billium\Documents\Data\IssueLegalDocument;
use Billium\Documents\Data\ReadBlobGrantRequest;
use Billium\Documents\Data\RequestDocumentRender;
use Billium\Documents\Data\StoredBlob;
use Billium\Documents\Data\StoreRenderBlob;
use Billium\Documents\Data\TemporaryBlobGrant;
use Billium\Documents\Enums\DiscountTaxOrder;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\TaxConvention;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Platform\Contracts\Installation\Installation;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Composer\InstalledVersions;
use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\TestCase;

require_once __DIR__.'/BilliumSchemaGrantsAndRlsTest.php';

final class BilliumDocumentsAndVaulterStorageTest extends TestCase
{
    private const string SELLER = 'seller:edufy_platform';

    private const string ACTOR = '01950000-0000-7000-8000-00000000a001';

    private const string SCHOOL = '01950000-0000-7000-8000-00000000a002';

    private const string ACCOUNT = '01950000-0000-7000-8000-00000000a003';

    private const string STAGE = '01950000-0000-7000-8000-00000000a004';

    private const string NODE = '01950000-0000-7000-8000-000000001001';

    private const string REV1 = '01950000-0000-7000-8000-000000002001';

    private const string REV2 = '01950000-0000-7000-8000-000000002002';

    private const string BLOB = 'vaulter:01950000-0000-7000-8000-00000000b001';

    public function test_p51_and_p52_use_real_production_composition(): void
    {
        $contracts = [
            'caller_context' => CallerContext::class,
            'financial_session_admission' => FinancialSessionAdmission::class,
            'financial_session_authority_client' => FinancialSessionAuthorityClient::class,
            'financial_authority_evidence' => FinancialAuthorityEvidence::class,
            'event_publisher' => EventPublisher::class,
            'rating_tax_snapshot' => TaxSnapshotPort::class,
            'document_tax_snapshot' => DocumentTaxSnapshotPort::class,
            'document_renderer' => DocumentRenderer::class,
            'document_storage' => DocumentStorage::class,
            'document_delivery' => EdufyEdoDocumentDelivery::class,
        ];
        foreach ($contracts as $key => $contract) {
            self::assertInstanceOf(config('edufy-billing-host.bindings.'.$key), app($contract));
        }
        $groups = config('edufy-billing-host.rls.scope_groups');
        self::assertCount(8, $groups);
        self::assertSame(152, array_sum(array_map(static fn ($group) => count($group['tables'] ?? $group['parents']), $groups)));
        self::assertFalse(config('edufy-billing-host.rls.enforce_for_table_owner'));
    }

    public function test_native_b2g_invoice_and_act_render_and_store_from_frozen_billium_basis(): void
    {
        BilliumPgFixture::install();
        $scope = $this->financialSession();
        $requisites = [
            'legalName' => 'Учебный центр', 'taxId' => '7701234567', 'kpp' => '770101001',
            'legalAddress' => 'Москва', 'bankName' => 'Казначейство', 'bik' => '004525988',
            'accountNumber' => '03100643000000017300', 'corrAccount' => '40102810545370000003',
            'eksAccountNumber' => '40102810545370000003', 'treasuryPersonalAccount' => '01234567890',
            'oktmo' => '45382000', 'kbk' => '00000000000000000130', 'ikz' => str_repeat('1', 36),
            'taxRegime' => 'osno',
        ];
        app(BilliumDocumentProfilesSeeder::class)->register(
            app(DocumentProfileRegistry::class), app(DocumentSeriesRegistry::class), $scope, $requisites, 1, '2026',
        );
        $documentScope = new BillingAccountScope($scope->sellerRef, $scope->environment, self::ACCOUNT);
        $ledger = app(Ledger::class);
        $terms = ['taxPoint' => '2026-01-15T00:00:00Z', 'reportingPeriodEnd' => '2026-01-31',
            'billingAccountRef' => self::ACCOUNT, 'school_scope_id' => self::SCHOOL];
        $finalizations = app(DocumentFinalizationService::class);
        $issuer = app(LegalDocumentIssuer::class);

        $invoiceRef = $invoiceLine = null;
        foreach (['invoice-p52', 'missing-treasury'] as $id) {
            $line = new DocumentLineBasis('line', 'ob-'.$id, 'comp-1', '1', '100.00', 10000, 0, 'RU_VAT_22', '0.2200', 'Курс');
            self::assertTrue($ledger->recordObligation(new RecordObligation(
                'record-'.$id, $documentScope, $line->obligationRef, 'basis-'.$id,
                'buyer', 'comp-1', new Money(12200, Currency::of('RUB')), 'sha256:'.str_repeat('a', 64),
            ))->accepted);
            self::assertTrue($ledger->createInvoice(new CreateInvoice(
                'draft-'.$id, $documentScope, $id, 'buyer', [new InvoiceLineInput($line->obligationRef, 2200)],
            ))->accepted);
            $buyer = $requisites;
            if ($id === 'missing-treasury') {
                unset($buyer['treasuryPersonalAccount']);
            }
            $finalizations->createDraft($this->draft($scope, 'fin-'.$id, DocumentType::Invoice, $id, $line, $buyer, $terms));
            $final = $finalizations->finalizeWithTaxPort($scope, 'fin-'.$id)->finalization;
            self::assertNotNull($final->approvedSnapshotDigest);
            try {
                $receipt = $issuer->issueInvoiceDocument(new IssueLegalDocument(
                    'issue-'.$id, $documentScope, $id, $id, 1, 'fin-'.$id,
                    $final->approvedSnapshotDigest, 'ru_government_invoice', '2026',
                ));
                if ($id === 'missing-treasury') {
                    self::assertFalse($receipt->accepted);

                    continue;
                }
                self::assertTrue($receipt->accepted, $receipt->detail);
                $invoiceRef = $receipt->body['legalDocumentRef'];
                $invoiceLine = $line;
            } catch (ProblemException $e) {
                if ($id !== 'missing-treasury') {
                    throw $e;
                }
                self::assertStringContainsString('treasuryPersonalAccount', $e->getMessage());
            }
        }

        self::assertIsString($invoiceRef);
        self::assertInstanceOf(DocumentLineBasis::class, $invoiceLine);
        $finalizations->createDraft($this->draft($scope, 'fin-act-p52', DocumentType::Act, $invoiceRef, $invoiceLine, $requisites, $terms));
        $actBasis = $finalizations->finalizeWithTaxPort($scope, 'fin-act-p52')->finalization;
        $act = $issuer->issueClosingDocument(new IssueClosingDocument(
            'issue-act-p52', $scope, DocumentType::Act, $invoiceRef, 1, 'fin-act-p52',
            $actBasis->approvedSnapshotDigest, 'ru_government_act', '2026',
        ));
        self::assertTrue($act->accepted, $act->detail);

        $renderCalls = [];
        $this->app->instance(HttpDocumentVaultClient::class, $this->files(function (RequestInterface $http) use (&$renderCalls): Response {
            $wire = $this->envelope($http, 'files.documents.store_immutable');
            $bytes = base64_decode($wire['payload']['content_base64'], true);
            self::assertStringStartsWith("%PDF-1.4\n", $bytes);
            self::assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n\z/', $bytes, $xref));
            self::assertSame("xref\n", substr($bytes, (int) $xref[1], 5));
            self::assertSame('2032-01-01T00:00:00.000000Z', $wire['payload']['legal_hold']['requested_until']);
            $digest = hash('sha256', $bytes);
            self::assertSame($wire['payload']['expected_sha256'], $digest);
            $renderCalls[] = $digest;

            return $this->response($wire, $this->stored($wire['payload']['expected_sha256'], strlen($bytes)));
        }));
        $this->app->forgetInstance(VaulterDocumentStorage::class);
        $renderer = app(DocumentRenderer::class);
        $rendering = app(DocumentRenderService::class);
        $bindingRows = DB::connection('commerce')->table('bil_document_render_bindings');
        foreach ([$invoiceRef, $act->body['legalDocumentRef']] as $index => $docRef) {
            foreach (['v1', 'v2'] as $version) {
                $request = $rendering->requestRender(new RequestDocumentRender(
                    $scope, 'render-p52-'.$index.'-'.$version, $docRef, 'ru-primary', $version, 'template-p52-'.$version,
                    'ru', $renderer->rendererName(), $renderer->rendererVersion(), 'renderer-p52',
                ));
                $rendering->executeRender($scope, $request->renderRequestRef);
            }
            self::assertSame($renderCalls[2 * $index], $renderCalls[2 * $index + 1]);
            self::assertSame(2, (clone $bindingRows)->where('legal_document_ref', $docRef)->count());
        }
    }

    public function test_inline_and_staged_store_replay_and_legal_hold_extension(): void
    {
        BilliumPgFixture::install();
        $this->caller();
        foreach ([31, 15_728_641] as $size) {
            $bytes = str_pad('%PDF-1.4', $size, ' ');
            $digest = hash('sha256', $bytes);
            $key = $this->binding('sha256:'.$digest);
            $storeCalls = $stagedInits = $received = $holdCalls = 0;
            $firstOperation = null;
            $storage = $this->storage($this->files(function (RequestInterface $http) use (
                $size, $digest, &$storeCalls, &$stagedInits, &$received, &$firstOperation, &$holdCalls,
            ): Response {
                $path = $http->getUri()->getPath();
                if ($path === '/internal/v1/document-uploads/init') {
                    $stagedInits++;
                    $wire = $this->envelope($http, 'files.documents.uploads.init');
                    self::assertSame($size, $wire['payload']['total_size_bytes']);
                    $url = 'https://files.test/internal/v1/document-uploads/'.self::STAGE;
                    $query = '?tenant=school:'.self::SCHOOL.'&environment=test';

                    return $this->response($wire, [
                        'staged_upload_id' => self::STAGE, 'drive_id' => '01950000-0000-7000-8000-00000000d001',
                        'upload_chunk_url' => $url.'/chunks'.$query, 'complete_url' => $url.'/complete'.$query,
                        'expires_at' => '2032-01-01T00:00:00Z', 'max_bytes' => 524288000,
                    ]);
                }
                if (str_ends_with($path, '/chunks')) {
                    self::assertSame((string) $received, $http->getHeaderLine('Upload-Offset'));
                    $received += $http->getBody()->getSize();

                    return new Response(200, ['Upload-Offset' => (string) $received], '{}');
                }
                if (str_ends_with($path, '/complete')) {
                    return $received === $size
                        ? new Response(200, [], json_encode(['staged_upload_id' => self::STAGE, 'status' => 'assembled'], JSON_THROW_ON_ERROR))
                        : new Response(422, [], '{"details":[{"reason":"files.staged_upload_incomplete"}]}');
                }
                if ($path === '/internal/v1/documents/apply-legal-hold') {
                    $holdCalls++;
                    $wire = $this->envelope($http, 'files.documents.apply_legal_hold');
                    $example = $this->example('files.documents.apply_legal_hold');
                    $example['effective_hold_until'] = $wire['payload']['requested_until'];

                    return $this->response($wire, $example);
                }
                self::assertSame('/internal/v1/documents/store-immutable', $path);
                $storeCalls++;
                $wire = $this->envelope($http, 'files.documents.store_immutable');
                $firstOperation ??= $wire['operation_id'];
                self::assertSame($firstOperation, $wire['operation_id']);
                self::assertSame($digest, $wire['payload']['expected_sha256']);
                self::assertSame('billing-legal-docs', $wire['payload']['drive_profile']);
                self::assertSame('statutory_accounting_402fz', $wire['payload']['legal_hold']['reason']);
                self::assertArrayNotHasKey('upload_key', $wire['payload']);
                self::assertArrayNotHasKey('byte_size', $wire['payload']);
                foreach ($wire['payload']['properties'] as $value) {
                    self::assertIsString($value);
                }
                self::assertSame(2026, $wire['payload']['reporting_year']);
                if ($size > 15_728_640) {
                    self::assertSame(self::STAGE, $wire['payload']['staged_upload_id']);
                    self::assertArrayNotHasKey('content_base64', $wire['payload']);
                } else {
                    self::assertArrayHasKey('content_base64', $wire['payload']);
                    self::assertArrayNotHasKey('staged_upload_id', $wire['payload']);
                }
                if ($storeCalls === 1) {
                    throw new RequestException('response lost after owner committed', $http);
                }

                return $this->response($wire, $this->stored($digest, $size), replayed: true);
            }));

            $command = new StoreRenderBlob(self::SELLER, 'test', $key, 'application/pdf', $bytes, 'sha256:'.$digest);
            try {
                $storage->store($command);
                self::fail('Missing simulated lost reply');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('timeout', $error->getMessage());
            }
            $blob = $storage->store($command);
            self::assertInstanceOf(StoredBlob::class, $blob);
            self::assertSame('vaulter:'.self::NODE.':'.self::REV1.':'.self::BLOB, $blob->blobRef);
            self::assertTrue($blob->replayed);
            self::assertSame($size, $blob->byteSize);
            self::assertSame($size > 15_728_640 ? 1 : 0, $stagedInits);
            self::assertFalse($storage->deleteOrphan(self::SELLER, 'test', $blob->blobRef));
            $longer = new StoreRenderBlob(self::SELLER, 'test', $key, 'application/pdf', $bytes, 'sha256:'.$digest,
                new DateTimeImmutable('2035-01-01T00:00:00Z'));
            self::assertTrue($storage->store($longer)->replayed);
            self::assertSame(1, $holdCalls);
        }
    }

    public function test_old_revision_grant_scanning_and_transaction_guards(): void
    {
        BilliumPgFixture::install();
        $this->caller();
        $old = 'vaulter:'.self::NODE.':'.self::REV1.':'.self::BLOB;
        $new = 'vaulter:'.self::NODE.':'.self::REV2.':'.self::BLOB;
        $this->binding(str_repeat('a', 64), $old);
        $this->binding(str_repeat('b', 64), $new);
        $calls = 0;
        $deny = false;
        $transport = $this->transport(function (RequestInterface $http) use (&$calls, &$deny): Response {
            $calls++;
            $wire = $this->envelope($http, 'files.documents.issue_read_grant');
            self::assertSame(self::NODE, $wire['payload']['node_id']);
            self::assertSame(self::REV1, $wire['payload']['revision_id']);
            self::assertSame(self::ACTOR, $wire['payload']['actor_id']);
            self::assertSame(self::BLOB, $wire['payload']['blob_ref']);
            self::assertSame(120, $wire['payload']['ttl_seconds']);
            if ($deny) {
                return new Response(403, [], '{}');
            }
            $grant = $this->example('files.documents.issue_read_grant');
            $grant['stream_url'] = 'https://files.test/internal/v1/document-downloads/for-old-revision';
            $grant['expires_at'] = (new DateTimeImmutable('+120 seconds'))->format(DATE_ATOM);

            return $this->response($wire, $grant);
        });
        $storage = $this->storage(new HttpDocumentVaultClient($this->endpoint(...), $this->catalog(), $transport));
        $request = new ReadBlobGrantRequest(self::SELLER, 'test', $old, self::ACTOR, 300);
        $before = new DateTimeImmutable;
        $grant = $storage->issueReadGrant($request);
        self::assertInstanceOf(TemporaryBlobGrant::class, $grant);
        self::assertSame($old, $grant->blobRef);
        self::assertGreaterThan($before, $grant->expiresAt);
        self::assertLessThanOrEqual(new DateTimeImmutable('+120 seconds'), $grant->expiresAt);
        self::assertStringEndsWith('/for-old-revision', $grant->temporaryUrl);
        $deny = true;
        try {
            $storage->issueReadGrant($request);
            self::fail('Files refusal of a non-clean revision was ignored');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('forbidden', $error->getMessage());
        }
        $db = DB::connection('commerce');
        $db->transaction(function () use ($storage, $request, $transport): void {
            foreach ([
                fn () => $storage->issueReadGrant($request),
                fn () => $storage->store(new StoreRenderBlob(self::SELLER, 'test', 'unknown', 'application/pdf', 'x', 'x')),
            ] as $call) {
                try {
                    $call();
                    self::fail('Adapter accepted I/O inside an open SQL transaction');
                } catch (LogicException $error) {
                    self::assertStringContainsString('transaction level zero', $error->getMessage());
                }
            }
            $direct = new WireClient($this->catalog(), $this->endpoint(), http: $transport);
            $result = $direct->call('files.documents.issue_read_grant', [
                'node_id' => self::NODE, 'revision_id' => self::REV1, 'blob_ref' => self::BLOB,
                'actor_id' => self::ACTOR, 'ttl_seconds' => 120, 'purpose' => 'billing_legal_document',
            ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
                'type' => 'school', 'owner' => 'files', 'id' => self::SCHOOL, 'purpose' => 'documents.issue_read_grant.test',
            ], 'files-audience-test-credential'));
            self::assertSame(ErrorCode::Unavailable, $result->error);
            self::assertSame(Outcome::NotApplied, $result->outcome);
            self::assertSame([['reason' => 'wire.in_transaction']], $result->details);
        });
        self::assertSame(2, $calls);
    }

    private function caller(): CallerContext
    {
        $caller = new Caller(self::SELLER, 'test', config('billium.installation_ref'), self::ACTOR);
        $context = new readonly class($caller) implements CallerContext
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
        };
        $this->app->instance(CallerContext::class, $context);
        $this->app->instance(DocumentRenderBindingStore::class, new DocumentRenderBindingStore($context));
        $previous = getenv('COMMERCE_FILES_ACTOR_CREDENTIAL');
        putenv('COMMERCE_FILES_ACTOR_CREDENTIAL=files-audience-test-credential');
        $this->beforeApplicationDestroyed(static fn () => putenv($previous === false
            ? 'COMMERCE_FILES_ACTOR_CREDENTIAL' : 'COMMERCE_FILES_ACTOR_CREDENTIAL='.$previous));

        return $context;
    }

    private function financialSession(): DocumentScope
    {
        $caller = $this->caller()->current();
        $support = InstalledVersions::getInstallPath('axiomasoft/billium-core').'/tests/Support';
        require_once $support.'/FixedSessionAdmission.php';
        require_once $support.'/SimulatedFinancialAuthorityEvidence.php';
        $tokens = new FixedSessionAdmission;
        $this->app->instance(FinancialSessionAdmission::class, $tokens);
        SimulatedFinancialAuthorityEvidence::reset();
        $issuer = SimulatedFinancialAuthorityEvidence::install($this->app);
        $api = app(Installation::class);
        $api->init($caller->installationRef);
        $open = ['owner-1', 1, 1, 1, 'evidence:open'];
        $issuer->issueTransition('open', 'p52-open', $open);
        $api->openSession('p52-open', ...$open);
        $activate = [1, 'certificate:p52', 'admission:p52', 'evidence:activate'];
        $issuer->issueTransition('activate', 'p52-activate', $activate);
        $api->activateSession('p52-activate', ...$activate);
        $tokens->set(FixedSessionAdmission::token($caller->installationRef, expiresIn: '+120 seconds'));
        SimulatedFinancialAuthorityEvidence::admitCurrent($this->app);

        return new DocumentScope($caller->sellerRef, $caller->environment);
    }

    private function draft(DocumentScope $scope, string $ref, DocumentType $type, string $economic, DocumentLineBasis $line, array $buyer, array $terms): CreateDocumentDraft
    {
        return new CreateDocumentDraft($scope, $ref, $type, $economic, 1, 'sha256:'.str_repeat('c', 64),
            'ru_b2g_ministry', 1, 'RUB', 2, TaxConvention::Exclusive, 'half_up', DiscountTaxOrder::DiscountBeforeTax, [$line], $buyer, $terms);
    }

    private function binding(string $digest, ?string $blob = null): string
    {
        $key = 'render:'.Str::uuid7();
        DB::connection('commerce')->table('bil_document_render_bindings')->insert([
            'seller_ref' => self::SELLER, 'environment' => 'test', 'upload_key' => $key,
            'legal_document_ref' => 'document:'.$key, 'document_number' => 'СЧ-Г-2026-000001',
            'document_category' => 'invoice', 'reporting_year' => 2026,
            'billing_account_ref' => 'billing_account:'.self::ACCOUNT, 'reporting_period_end' => '2026-01-31',
            'issued_at' => '2026-01-15T00:00:00Z', 'scope_type' => 'school', 'scope_id' => self::SCHOOL,
            'operation_id' => (string) Str::uuid7(), 'output_digest' => $digest, 'blob_ref' => $blob,
        ]);

        return $key;
    }

    private function storage(HttpDocumentVaultClient $client): VaulterDocumentStorage
    {
        return new VaulterDocumentStorage(app(DocumentRenderBindingStore::class), $client, new StatutoryRetentionCalculator, app(CallerContext::class));
    }

    private function files(callable $handler): HttpDocumentVaultClient
    {
        return new HttpDocumentVaultClient($this->endpoint(...), $this->catalog(), $this->transport($handler));
    }

    private function transport(callable $handler): Client
    {
        return new Client(['handler' => static fn (RequestInterface $request) => Create::promiseFor($handler($request))]);
    }

    private function endpoint(): OwnerEndpoint
    {
        return new OwnerEndpoint('commerce', 'files', 'https://files.test', str_repeat('w', 32), testing: true);
    }

    private function catalog(): ContractCatalog
    {
        return new ContractCatalog(dirname(__DIR__, 5).'/contracts');
    }

    private function envelope(RequestInterface $request, string $operationId): array
    {
        self::assertSame(0, DB::connection('commerce')->transactionLevel());
        $catalog = $this->catalog();
        $schema = $catalog->operation($operationId)->requestSchemaId;
        $json = (string) $request->getBody();
        self::assertSame([], $catalog->validator()->validate(json_decode($json, flags: JSON_THROW_ON_ERROR), $schema));

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function response(array $wire, array $result, bool $replayed = false): Response
    {
        return new Response(200, $replayed ? ['Edufy-Idempotent-Replay' => 'true'] : [], json_encode([
            'operation_id' => $wire['operation_id'], 'status' => 'done', 'revision' => 1, 'data' => ['result' => $result],
        ], JSON_THROW_ON_ERROR));
    }

    private function stored(string $digest, int $size): array
    {
        return array_replace($this->example('files.documents.store_immutable'), ['sha256' => $digest, 'size_bytes' => $size]);
    }

    private function example(string $id): array
    {
        $path = dirname(__DIR__, 5).'/contracts/files/http/v1/operations.json';
        $operations = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['operations'];

        return array_column($operations, 'examples', 'id')[$id]['response']['data']['result'];
    }
}
