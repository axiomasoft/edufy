<?php

declare(strict_types=1);

namespace Billing\Tests\Feature\Webhooks;

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Contracts\CreditEntryType;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Str;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Symfony\Component\Process\Process;
use Tests\Support\TestResourceGuard;
use Tests\TestCase;

require_once __DIR__.'/support.php';

final class WebhookConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
        paymentsSetPaymentDriver(driver: 'fake');
        config(['billing.webhook.backoff_base_seconds' => 0]);
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        paymentsSetPaymentDriver(driver: null);

        parent::tearDown();
    }

    public function test_two_workers_process_one_purchase_for_the_same_webhook(): void
    {
        $school = School::factory()->create();
        paymentsSchoolAccount(school: $school);
        paymentsSetPostpaidInvoicing(school: $school, enabled: false);

        $invoiceId = app(IssueInvoice::class)->execute(
            schoolId: $school->id,
            amount: '2500.00',
            items: paymentsCreditPackItems(),
        );

        $externalId = (string) Str::uuid7();
        $paymentId = app(RegisterPayment::class)->execute(
            invoiceId: $invoiceId,
            provider: PaymentProvider::Yookassa,
            externalId: $externalId,
        );

        $received = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => 'evt_concurrent_purchase',
                'event_type' => 'payment.succeeded',
                'external_payment_id' => $externalId,
            ],
        );

        $webhookId = $received['webhook_id'];
        $this->assertIsString($webhookId);

        $barrier = storage_path('framework/testing/webhook-'.Str::uuid());
        mkdir($barrier, recursive: true);
        $configPath = $barrier.'/config.json';
        file_put_contents($configPath, json_encode([
            'webhook_id' => $webhookId,
            'barrier' => $barrier,
        ], JSON_THROW_ON_ERROR));

        $worker = base_path('modules/commerce/Billing/tests/Feature/Webhooks/Fixtures/webhook-process-worker.php');
        $env = [
            'TEST_RUN_ID' => TestResourceGuard::runId(),
            'APP_ENV' => 'testing',
            'DB_DATABASE' => TestResourceGuard::databaseName(),
            'LARAVEL_STORAGE_PATH' => TestResourceGuard::storageRoot(),
            'FILESYSTEM_DISK' => 'testing',
        ];

        $processes = [];
        for ($slot = 1; $slot <= 2; $slot++) {
            $process = new Process([PHP_BINARY, $worker, $configPath, (string) $slot], base_path(), $env, null, 60);
            $process->start();
            $processes[] = $process;
        }

        $deadline = microtime(true) + 20;
        for ($slot = 1; $slot <= 2; $slot++) {
            $process = $processes[$slot - 1];
            while (! is_file($barrier.'/ready-'.$slot)) {
                if (! $process->isRunning() || microtime(true) > $deadline) {
                    self::fail('Webhook worker '.$slot.' did not reach the barrier: '.$process->getErrorOutput().$process->getOutput());
                }
                usleep(20_000);
            }
        }
        file_put_contents($barrier.'/release', '1');

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        $okCount = collect($results)->where('result', 'ok')->count();
        self::assertSame(2, $okCount, json_encode($results, JSON_THROW_ON_ERROR));

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($paymentId, $invoiceId, $webhookId): void {
            self::assertSame(1, CreditEntry::query()->where('entry_type', CreditEntryType::Purchase->value)->count());
            self::assertSame('succeeded', Payment::query()->findOrFail($paymentId)->status->value);
            self::assertSame('paid', Invoice::query()->findOrFail($invoiceId)->status->value);
            self::assertSame('processed', PaymentWebhook::query()->findOrFail($webhookId)->status->value);
        });

        foreach (glob($barrier.'/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($barrier);
    }
}
