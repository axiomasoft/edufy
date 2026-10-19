<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\CarrierInventory;

/** Registered carriers must match the manifest and exist. A missing one is an error, not a successful sweep or purge. */
final class CarrierReconciler implements CarrierInventory
{
    /** @var list<string> */
    public const REGISTERED = [
        'audit_log',
        'audit_projection',
        'audit_projection_cursor',
        'set_scope_ancestry',
        'domain_event_inbox',
        'domain_event_outbox',
        'carrier_audit',
        'carrier_inbox',
        'carrier_outbox',
        'carrier_intents',
        'carrier_policy_snapshot',
        'carrier_policy_override',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
    ];

    /** @var list<string> */
    private const FRAMEWORK = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations'];

    /** @var list<string> */
    private const PLATFORM = ['audit_log', 'domain_event_inbox', 'domain_event_outbox'];

    public function assertReady(): void
    {
        $expected = $this->expectedFromManifest();
        $missingRegistration = array_values(array_diff($expected, self::REGISTERED));
        if ($missingRegistration !== []) {
            throw new LogicException('Registered carriers do not match the manifest: '.implode(', ', $missingRegistration));
        }
        $missing = [];
        foreach (self::REGISTERED as $table) {
            $row = DB::selectOne('SELECT to_regclass(?) AS relation', [$table]);
            if ($row === null || $row->relation === null) {
                $missing[] = $table;
            }
        }
        if ($missing !== []) {
            throw new LogicException('Missing registered carrier: '.implode(', ', $missing));
        }
    }

    /** @return list<string> */
    private function expectedFromManifest(): array
    {
        $path = $this->manifestPath();
        $document = json_decode((string) file_get_contents($path), true);
        if (! is_array($document) || ! is_array($document['objects'] ?? null)) {
            throw new LogicException('Registered carriers do not match the manifest: unreadable');
        }
        $names = [];
        foreach ($document['objects'] as $object) {
            if (! is_array($object) || ($object['kind'] ?? null) !== 'table' || ! is_string($object['name'] ?? null)) {
                continue;
            }
            $name = $object['name'];
            $owner = $object['owner_service'] ?? null;
            $technical = ($object['technical_carrier'] ?? false) === true;
            if (($technical && in_array($owner, ['platform', 'runtime'], true)) || ($owner === 'platform' && in_array($name, self::PLATFORM, true)) || ($owner === 'runtime' && in_array($name, self::FRAMEWORK, true))) {
                $names[] = $name;
            }
        }
        $names = array_values(array_unique($names));
        sort($names);
        if ($names === []) {
            throw new LogicException('Registered carriers do not match the manifest: no carriers');
        }

        return $names;
    }

    private function manifestPath(): string
    {
        foreach ([base_path('bootstrap/catalog/data-ownership.json'), base_path('architecture/manifests/data-ownership.json'), dirname(base_path(), 2).'/architecture/manifests/data-ownership.json'] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        throw new LogicException('Registered carriers do not match the manifest: file missing');
    }
}
