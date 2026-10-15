<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;
use Marketplace\Contracts\RecordAuthorPayout;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Marketplace\Tests\Support\AuditTrail;
use Marketplace\Tests\Support\IdentityWorld;

// C4.1: boots apps/commerce exactly as ServiceTestCase does for this run (EDUFY_TEST_* from tools/bin/test).
$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$app = ServiceWorker::boot();
/** @var list<string> $argv */
/** @var array{mode:string,name:string,actor?:string,author?:string,profile:string,purchase?:string,reference?:string,amount?:string} $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
DB::statement("SET lock_timeout = '30s'");
DB::select("SELECT set_config('application_name', ?, false)", [$input['name']]);

foreach (['IdentityWorld', 'AuditTrail'] as $support) {
    if (! class_exists('Marketplace\\Tests\\Support\\'.$support)) {
        require dirname(__DIR__, 2).'/Support/'.$support.'.php';
    }
}
// Owner doubles of identity (actor authority) and the platform audit log, shared with the test via run storage.
$world = IdentityWorld::bind();
if (is_string($input['actor'] ?? null)) {
    $world->administrators[$input['actor']] = true;
}
AuditTrail::bind(fresh: false);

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
