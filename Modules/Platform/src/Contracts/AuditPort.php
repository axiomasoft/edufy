<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface AuditPort
{
    public function write(AuditRecord $record): AuditKey;

    /** Доступ к Sensitive-PII выполняется только после успешной записи read-события. */
    // Внешняя транзакция запрещена: read-событие должно пережить откат вызывающего кода.
    public function sensitiveRead(AuditRecord $record, callable $read): mixed;

    public function find(AuditKey $key): ?AuditRecord;
}
