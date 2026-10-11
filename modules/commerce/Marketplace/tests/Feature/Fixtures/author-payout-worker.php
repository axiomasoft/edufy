<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Marketplace\Contracts\RecordAuthorPayout;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 6);
require $root.'/tests/bootstrap.php';
/** @var Application $app */
$app = require $root.'/bootstrap/app.php';
app(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
/** @var list<string> $argv */
/** @var array{mode:string,name:string,actor?:string,author?:string,profile:string,purchase?:string,reference?:string,amount?:string} $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
DB::statement("SET lock_timeout = '30s'");
DB::select("SELECT set_config('application_name', ?, false)", [$input['name']]);

try {
    if ($input['mode'] === 'payout') {
        $actor = $input['actor'] ?? null;
        $author = $input['author'] ?? null;
        $reference = $input['reference'] ?? null;
        $amount = $input['amount'] ?? null;
        if (! is_string($actor) || ! is_string($author) || ! is_string($reference) || ! is_string($amount)) {
            throw new InvalidArgumentException('Payout worker input is incomplete.');
        }
        $entryId = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): string => app(RecordAuthorPayout::class)->recordConfirmed(
            actorId: $actor,
            authorId: $author,
            referenceKey: $reference,
            reference: ['provider' => 'concurrency-fixture'],
            currency: 'RUB',
            amount: $amount,
        ));
    } else {
        $purchaseId = $input['purchase'] ?? null;
        if (! is_string($purchaseId)) {
            throw new InvalidArgumentException('Ledger worker purchase is required.');
        }
        $purchase = MktPurchase::query()->findOrFail($purchaseId);
        $entryId = DB::transaction(function () use ($input, $purchase): string {
            $ledger = app(AuthorLedger::class);
            $entry = $input['mode'] === 'sale'
                ? $ledger->recordSaleIncome($purchase, $input['profile'])
                : $ledger->recordRefundReversal($purchase, $input['profile']);

            return $entry->id;
        });
    }
    $result = ['status' => 'ok', 'entry_id' => $entryId];
} catch (Throwable $exception) {
    $result = ['status' => 'denied', 'error' => $exception::class, 'message' => $exception->getMessage()];
}

echo json_encode($result, JSON_THROW_ON_ERROR);
