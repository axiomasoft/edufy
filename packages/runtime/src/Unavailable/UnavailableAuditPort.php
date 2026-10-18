<?php

declare(strict_types=1);

namespace Edufy\Runtime\Unavailable;

use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Default kernel adapter: fails closed before SQL/IO when no owner-local audit binding is installed.
 * sensitiveRead() never runs the read callback, so Sensitive-PII is not exposed without an audit record.
 */
final class UnavailableAuditPort implements AuditPort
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
        throw new CapabilityUnavailable('runtime.audit.record', 'runtime', 'owner_binding_unconfigured');
    }
}
