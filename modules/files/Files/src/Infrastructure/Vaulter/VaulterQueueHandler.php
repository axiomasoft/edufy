<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;
use LogicException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\TenantFailure;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Jobs\PurgeDriveJob;
use Vaulter\Drive\Jobs\Uploads\ScanFileRevision;

final class VaulterQueueHandler extends CallQueuedHandler
{
    private const array JOBS = [ScanFileRevision::class, PurgeDriveJob::class];

    public static function payload(?string $connection, ?string $queue, array $payload): array
    {
        $command = $payload['data']['command'] ?? null;
        if (($payload['job'] ?? null) !== CallQueuedHandler::class.'@call'
            || (! $command instanceof ScanFileRevision && ! $command instanceof PurgeDriveJob)) {
            return [];
        }

        $tenant = app(EdufyVaulterTenantResolver::class);
        if ($command->tenantId !== $tenant->current()) {
            throw new TenantFailure('denied');
        }

        // Laravel uses the same CallQueuedHandler for every object job. Give only these two a central entry point.
        $payload['job'] = self::class.'@call';
        $payload['data']['tenant_type'] = explode(':', $tenant->toDomainTenantRef(), 2)[0];

        return $payload;
    }

    protected function getCommand(array $data): ScanFileRevision|PurgeDriveJob
    {
        $name = $data['commandName'] ?? null;
        if (! in_array($name, self::JOBS, true) || ! is_string($data['command'] ?? null)) {
            throw new TenantFailure('denied');
        }

        $command = unserialize($data['command'], ['allowed_classes' => [$name]]);
        if (! $command instanceof $name || $command->middleware !== [] || $command->chained !== []) {
            throw new TenantFailure('denied');
        }

        return $command;
    }

    protected function dispatchThroughMiddleware(Job $job, $command): mixed
    {
        $type = $job->payload()['data']['tenant_type'] ?? '';
        $key = new TenantKey($type, $type === 'platform' ? null : $command->tenantId);
        $dispatch = function () use ($job, $command): mixed {
            if ($command->tenantId !== app(EdufyVaulterTenantResolver::class)->current()) {
                throw new TenantFailure('denied');
            }

            return $command instanceof ScanFileRevision
                ? $this->dispatchScan($job, $command)
                : parent::dispatchThroughMiddleware($job, $command);
        };

        if ($key->isPlatform()) {
            return $dispatch();
        }

        return app(TenantRuntime::class)->run(
            Selection::tenant(new IsolationIdentity($key->type, $key->id), new ProfileRef('laravel-scoped', 1)),
            new Purpose('files:vaulter-queue'),
            $dispatch,
        );
    }

    private function dispatchScan(Job $job, ScanFileRevision $command): mixed
    {
        $connection = app(VaulterDatabase::class)->connection();
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Scan work must claim its lease outside any existing transaction.');
        }

        // Middleware and snapshot reads need RLS between the claim and settlement transactions.
        $connection->statement("SELECT set_config('vaulter.tenant_id', ?, false)", [$command->tenantId]);
        try {
            return parent::dispatchThroughMiddleware($job, $command);
        } finally {
            $connection->statement('RESET vaulter.tenant_id');
        }
    }
}
