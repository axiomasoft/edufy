<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

interface ErasureReceiptStore
{
    public function find(string $requestId): ?ErasureCompletionReceipt;

    public function record(ErasureCompletionReceipt $receipt): void;
}
