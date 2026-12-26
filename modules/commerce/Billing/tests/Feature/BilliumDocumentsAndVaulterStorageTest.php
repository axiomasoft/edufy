<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Infrastructure\BilliumRust\AtolFiscalClient;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\ProviderHttpEgress;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\BilliumRust\YooKassaClient;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billing\Infrastructure\Documents\DeterministicPdf;
use Billing\Tests\Support\SignedBilliumHttpFake;
use DateTimeImmutable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class BilliumDocumentsAndVaulterStorageTest extends TestCase
{
    public function test_rust_billing_host_resolves_pdf_and_vault_services_without_legacy_rls(): void
    {
        (new SignedBilliumHttpFake)->installIntoConfig();
        self::assertNull(config('edufy-billing-host.rls'));
        self::assertInstanceOf(BilliumRustPaymentFacade::class, app(BilliumRustPaymentFacade::class));
        self::assertInstanceOf(PullHostSpiWorker::class, app(PullHostSpiWorker::class));
        self::assertInstanceOf(HttpDocumentVaultClient::class, app(HttpDocumentVaultClient::class));
        self::assertInstanceOf(AtolFiscalClient::class, app(AtolFiscalClient::class));
        self::assertInstanceOf(YooKassaClient::class, app(YooKassaClient::class));
        self::assertInstanceOf(HostAuthorityCredentials::class, app(HostAuthorityCredentials::class));
        self::assertInstanceOf(ProviderHttpEgress::class, app(ProviderHttpEgress::class));
    }

    public function test_deterministic_pdf_produces_identical_valid_pdf_bytes(): void
    {
        $issued = new DateTimeImmutable('2026-01-15T10:00:00Z');
        $docId = substr(hash('sha256', 'doc-p52'), 0, 32);
        $render = static function () use ($issued, $docId): string {
            $pdf = new DeterministicPdf;
            $pdf->paragraph('Счёт на оплату № СЧ-2026-000001', 17);
            $pdf->paragraph('15.01.2026');
            $pdf->row([[261, 'Продавец'], [262, 'Покупатель']]);
            $pdf->paragraph('Итого 122,00 RUB', 12);

            return $pdf->bytes('Счёт на оплату № СЧ-2026-000001', $issued, $docId);
        };
        $first = $render();
        $second = $render();
        self::assertSame($first, $second);
        self::assertStringStartsWith("%PDF-1.4\n", $first);
        self::assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n\z/', $first, $xref));
        self::assertSame("xref\n", substr($first, (int) $xref[1], 5));
    }

    public function test_http_document_vault_client_enforces_tx0_and_stores_immutable_pdf(): void
    {
        $root = dirname(__DIR__, 5);
        $catalog = new ContractCatalog($root.'/contracts');
        $operations = json_decode(file_get_contents($root.'/contracts/files/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        $example = array_column($operations['operations'], 'examples', 'id')['files.documents.store_immutable']['response']['data']['result'];
        $pdf = new DeterministicPdf;
        $pdf->paragraph('Test PDF');
        $bytes = $pdf->bytes('Test PDF', new DateTimeImmutable('2026-01-15T10:00:00Z'), str_repeat('a', 32));
        $sha = hash('sha256', $bytes);
        $calls = 0;

        $http = new Client(['handler' => static function (RequestInterface $req) use ($example, $sha, $bytes, &$calls) {
            $calls++;
            $wire = json_decode((string) $req->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($sha, $wire['payload']['expected_sha256']);
            $result = array_replace($example, [
                'node_id' => (string) Str::uuid7(),
                'revision_id' => (string) Str::uuid7(),
                'sha256' => $sha,
                'size_bytes' => strlen($bytes),
            ]);

            return Create::promiseFor(new Response(200, [], json_encode([
                'operation_id' => $wire['operation_id'],
                'status' => 'done',
                'revision' => 1,
                'data' => ['result' => $result],
            ], JSON_THROW_ON_ERROR)));
        }]);

        $vault = new HttpDocumentVaultClient(
            static fn () => new OwnerEndpoint('commerce', 'files', 'https://files.test', str_repeat('w', 32), testing: true),
            $catalog,
            $http,
        );
        $school = (string) Str::uuid7();
        $ctx = new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'files', 'id' => $school, 'purpose' => 'documents.store_immutable.test',
        ], 'actor-credential');
        $payload = [
            'drive_profile' => 'billing-legal-docs',
            'folder_path' => '/test/2026/invoice',
            'filename' => 'inv-1.pdf',
            'content_type' => 'application/pdf',
            'document_category' => 'invoice',
            'reporting_year' => 2026,
            'legal_hold' => ['reason' => 'statutory_accounting_402fz', 'requested_until' => '2032-01-01T00:00:00.000000Z'],
            'properties' => ['legal_document_ref' => 'doc-1'],
            'expected_sha256' => $sha,
            'content_base64' => base64_encode($bytes),
        ];

        $result = $vault->call('files.documents.store_immutable', $payload, $ctx);
        self::assertTrue($result->ok());
        self::assertSame(1, $calls);

        DB::transaction(function () use ($vault, $payload, $ctx, &$calls): void {
            try {
                $vault->call('files.documents.store_immutable', $payload, $ctx);
                self::fail('Vault call must reject non-zero SQL transaction depth');
            } catch (LogicException $e) {
                self::assertStringContainsString('Tx0', $e->getMessage());
            }
            self::assertSame(1, $calls);
        });
    }
}
