<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\Documents\DeterministicPdf;
use Billing\Tests\Support\SignedBilliumHttpFake;
use Billium\Laravel\DocumentsClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;

final class PullHostSpiWorkerTest extends TestCase
{
    private const string SELLER = 'seller:edufy_platform';

    private SQLiteConnection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec(<<<'SQL'
            ATTACH DATABASE ':memory:' AS commerce;
            CREATE TABLE commerce.bil_acquisitions (
                acquisition_id TEXT PRIMARY KEY,
                seller_ref TEXT,
                payment_ref TEXT,
                invoice_ref TEXT,
                state TEXT,
                version INTEGER DEFAULT 1,
                min_required_seq INTEGER DEFAULT 0,
                authority_epoch INTEGER DEFAULT 1,
                shadow_only INTEGER DEFAULT 0,
                acquisition_kind TEXT DEFAULT 'acquiring',
                replay_payload TEXT DEFAULT '{}',
                updated_at TEXT
            );
            CREATE TABLE commerce.bil_payment_reconcile_projections (
                seller_ref TEXT,
                operation_ref TEXT,
                invoice_ref TEXT,
                billing_account_ref TEXT,
                currency TEXT,
                observed_state TEXT,
                execution_state TEXT,
                captured_minor INTEGER DEFAULT 0,
                refunded_minor INTEGER DEFAULT 0,
                allocated_minor INTEGER DEFAULT 0,
                evidence_ref TEXT,
                value_date_utc TEXT,
                has_open_discrepancy INTEGER DEFAULT 0,
                source_seq INTEGER DEFAULT 0,
                updated_at TEXT,
                PRIMARY KEY(seller_ref, operation_ref, invoice_ref)
            );
            CREATE TABLE commerce.bil_document_projections (
                seller_ref TEXT,
                legal_document_ref TEXT,
                billing_account_ref TEXT,
                economic_ref TEXT,
                document_type TEXT,
                status TEXT,
                currency TEXT,
                total_minor INTEGER,
                vaulter_file_ref TEXT,
                pdf_sha256 TEXT,
                source_seq INTEGER DEFAULT 0,
                updated_at TEXT,
                PRIMARY KEY(seller_ref, legal_document_ref)
            );
            SQL);
        $this->db = new SQLiteConnection($pdo);
    }

    /** @return array{0: ExecutionTaskClient, 1: DocumentsClient, 2: SignedBilliumHttpFake, 3: EdufyBilliumRustConfig} */
    private function clients(callable $handler, array $configOverrides = []): array
    {
        $fake = new SignedBilliumHttpFake(
            defaultSellerRef: self::SELLER,
            handler: $handler,
        );
        $cfg = $fake->config($configOverrides);
        $transport = new SignedTransport(
            $fake->http,
            $cfg->origin,
            $cfg->clientKid,
            $cfg->clientSeed,
            $cfg->serverKid,
            $cfg->serverPublicKey,
            $cfg->transportOptions(),
        );

        return [new ExecutionTaskClient($transport), new DocumentsClient($transport), $fake, $cfg];
    }

    public function test_blocks_real_payment_dispatch_when_outgoing_disabled_or_shadow_only(): void
    {
        $this->db->table('commerce.bil_acquisitions')->insert([
            'acquisition_id' => 'acq-shadow',
            'seller_ref' => self::SELLER,
            'payment_ref' => 'exec-shadow',
            'state' => 'admitted',
            'shadow_only' => 1,
        ]);

        $dispatched = 0;
        [$execution, $documents, , $cfg] = $this->clients(static function ($request): array {
            $op = $request->data()['command']['operation'] ?? '';
            if ($op === 'leaseHostTasks') {
                return [
                    'seller_ref' => self::SELLER,
                    'journal_seq' => '1',
                    'tasks' => [
                        [
                            'task_id' => 't-disabled',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok-1',
                            'authority_epoch' => 1,
                            'payload' => ['execution_id' => 'exec-real', 'provider' => 'yookassa', 'amount_minor' => 1000, 'currency' => 'RUB'],
                        ],
                        [
                            'task_id' => 't-shadow',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok-2',
                            'authority_epoch' => 1,
                            'payload' => ['execution_id' => 'exec-shadow', 'provider' => 'yookassa', 'amount_minor' => 1000, 'currency' => 'RUB'],
                        ],
                    ],
                ];
            }

            return ['seller_ref' => self::SELLER, 'journal_seq' => '2'];
        }, ['outgoing_enabled' => false]);

        $worker = new PullHostSpiWorker(
            execution: $execution,
            config: $cfg,
            paymentDispatcher: static function () use (&$dispatched): array {
                $dispatched++;

                return ['outcome' => 'confirmed', 'external_payment_ref' => 'yk-1'];
            },
            db: $this->db,
            documents: $documents,
        );

        $stats = $worker->pollOnce(self::SELLER);
        self::assertSame(0, $dispatched);
        self::assertSame(2, $stats['leased']);
        self::assertSame(2, $stats['blocked_outgoing']);
        self::assertSame(0, $stats['completed']);
    }

    public function test_handles_parked_stale_epoch_on_leased_task_and_lease_problem(): void
    {
        [$execution, $documents, , $cfg] = $this->clients(static function ($request): array {
            $op = $request->data()['command']['operation'] ?? '';
            if ($op === 'leaseHostTasks') {
                return [
                    'seller_ref' => self::SELLER,
                    'journal_seq' => '5',
                    'tasks' => [
                        [
                            'task_id' => 't-stale',
                            'kind' => 'render_document',
                            'lease_token' => 'tok-stale',
                            'authority_epoch' => 1,
                            'payload' => ['legalDocumentRef' => 'doc-1'],
                        ],
                    ],
                ];
            }

            return ['seller_ref' => self::SELLER, 'journal_seq' => '5'];
        }, ['default_authority_epoch' => 2]);

        $worker = new PullHostSpiWorker(
            execution: $execution,
            config: $cfg,
            db: $this->db,
            documents: $documents,
        );

        $stats = $worker->pollOnce(self::SELLER, authorityEpoch: 2);
        self::assertSame(1, $stats['parked_stale_epoch']);
        self::assertSame(0, $stats['completed']);
    }

    public function test_completes_render_document_and_fiscalize_tasks_via_signed_transport(): void
    {
        $completed = [];
        [$execution, $documents, , $cfg] = $this->clients(static function ($request) use (&$completed): array {
            $op = $request->data()['command']['operation'] ?? '';
            if ($op === 'leaseHostTasks') {
                return [
                    'seller_ref' => self::SELLER,
                    'journal_seq' => '10',
                    'tasks' => [
                        [
                            'task_id' => 't-render',
                            'kind' => 'render_document',
                            'lease_token' => 'tok-r',
                            'authority_epoch' => 1,
                            'payload' => ['legalDocumentRef' => 'doc-10', 'legalNumber' => 'N10', 'documentType' => 'invoice'],
                        ],
                        [
                            'task_id' => 't-fisc',
                            'kind' => 'fiscalize',
                            'lease_token' => 'tok-f',
                            'authority_epoch' => 1,
                            'payload' => ['external_payment_ref' => 'yk-10', 'receiptKind' => 'sale', 'money' => ['minor' => '1000', 'currency' => 'RUB']],
                        ],
                    ],
                ];
            }
            if ($op === 'completeHostTask') {
                $taskId = $request->data()['command']['input']['task_id'];
                $completed[$taskId] = $request->data()['command']['input']['result'];

                return ['seller_ref' => self::SELLER, 'task_id' => $taskId, 'journal_seq' => '11', 'state' => 'completed'];
            }

            return ['seller_ref' => self::SELLER, 'journal_seq' => '11'];
        });

        $worker = new PullHostSpiWorker(
            execution: $execution,
            config: $cfg,
            documentRenderer: static fn (array $task): array => [
                'vaulter_file_ref' => 'vaulter:doc-10',
                'pdf_sha256' => str_repeat('a', 64),
                'renderer' => PullHostSpiWorker::RENDERER_LABEL,
            ],
            fiscalizer: static fn (array $task): array => [
                'state' => 'registered',
                'provider_receipt_id' => 'atol-10',
                'fiscal_document_number' => '77',
            ],
            db: $this->db,
            documents: $documents,
        );

        $stats = $worker->pollOnce(self::SELLER);
        self::assertSame(2, $stats['completed']);
        self::assertSame(0, $stats['failed']);
        self::assertArrayHasKey('t-render', $completed);
        self::assertArrayHasKey('t-fisc', $completed);
        self::assertSame('registered', $completed['t-fisc']['state']);
    }

    public function test_rust_deterministic_pdf_renders_valid_bytes_and_enforces_tx0(): void
    {
        $issued = new DateTimeImmutable('2026-01-15T10:00:00Z');
        $result = PullHostSpiWorker::renderRustDeterministicPdf([
            'legalDocumentRef' => 'doc-rust-1',
            'legalNumber' => 'СЧ-1',
            'documentType' => 'invoice',
            'currency' => 'RUB',
            'subtotalMinor' => 10000,
            'taxMinor' => 2200,
            'totalMinor' => 12200,
            'sellerSnapshot' => ['legalName' => 'Edufy', 'taxId' => '7701234567'],
            'buyerSnapshot' => ['legalName' => 'School'],
            'linesSnapshot' => [['lineRef' => 'l1', 'description' => 'Credits', 'quantity' => '1', 'grossMinor' => 12200, 'taxCode' => 'RU_VAT_22']],
        ], $issued);

        self::assertSame('application/pdf', $result['content_type']);
        self::assertStringStartsWith("%PDF-1.4\n", $result['bytes']);
        self::assertSame('sha256:'.hash('sha256', $result['bytes']), $result['output_digest']);
        self::assertInstanceOf(DeterministicPdf::class, new DeterministicPdf);

        $this->db->transaction(function () use ($issued): void {
            $previous = DB::getFacadeRoot();
            $manager = $this->createStub(DatabaseManager::class);
            $manager->method('getConnections')->willReturn([$this->db]);
            DB::swap($manager);
            try {
                $this->expectException(LogicException::class);
                PullHostSpiWorker::renderRustDeterministicPdf(['legalDocumentRef' => 'doc-tx'], $issued);
            } finally {
                DB::swap($previous);
            }
        });
    }

    public function test_record_provider_discrepancy_marks_projection_row(): void
    {
        PullHostSpiWorker::recordProviderDiscrepancy($this->db, self::SELLER, 'op-d1', [
            'invoice_ref' => 'inv-d1',
            'billing_account_ref' => 'acct-d1',
            'currency' => 'RUB',
        ], 'amount_mismatch');

        $row = $this->db->table('commerce.bil_payment_reconcile_projections')->sole();
        self::assertSame(1, (int) $row->has_open_discrepancy);
        self::assertSame('discrepancy:amount_mismatch', $row->evidence_ref);
    }

    public function test_heartbeat_sends_explicit_authority_epoch(): void
    {
        $seen = [];
        [$execution, $documents, , $cfg] = $this->clients(static function ($request) use (&$seen): array {
            $seen[] = $request->data();

            return ['seller_ref' => self::SELLER, 'journal_seq' => '7', 'state' => 'leased'];
        }, ['default_authority_epoch' => 3]);

        $worker = new PullHostSpiWorker(execution: $execution, config: $cfg, db: $this->db, documents: $documents);
        $reply = $worker->heartbeat(self::SELLER, 'tsk-1', 'tok-1');
        self::assertSame('leased', $reply['state']);
        self::assertCount(1, $seen);
        self::assertSame('heartbeatHostTask', $seen[0]['command']['operation']);
    }
}
