<?php

declare(strict_types=1);

namespace Edufy\Runtime\Audit;

use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * B1.1: the audit trail is owner-local (edufy/outbox OwnerAuditLog writes into the owner's own schema). A service without
 * a schema (the admin BFF) owns no data and has no audit carrier: this named adapter fails closed before any SQL/IO.
 * sensitiveRead() never runs the read callback, so Sensitive-PII is not exposed without an audit record.
 * Bound only when service.json db.schema is null; never a fallback for an owner service.
 */
final class SchemalessAuditPort implements AuditPort
{
    public function write(AuditRecord $record): never
    {
        $this->unavailable();
    }

    public function sensitiveRead(AuditRecord $record, callable $read): never
    {
        $this->unavailable();
    }

    public function find(AuditKey $key): never
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new CapabilityUnavailable('runtime.audit.record', 'runtime', 'schemaless_service');
    }
}
