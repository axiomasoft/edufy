<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;

interface OfficeRunQueueDispatcher
{
    public function enqueueResume(string $tenantId, string $runId): void;
}

final readonly class LaravelOfficeRunQueueDispatcher implements OfficeRunQueueDispatcher
{
    public function __construct(
        private BusDispatcher $bus,
    ) {}

    public function enqueueResume(string $tenantId, string $runId): void
    {
        $this->bus->dispatch(new ResumeOfficeRun($tenantId, $runId));
    }
}

/** The broker may restore a school frame only for these scalar-ID package jobs. */
final class SatelliteQueueHandler extends \Illuminate\Queue\CallQueuedHandler
{
    private const array JOBS = [
        ResumeOfficeRun::class,
        \Vaulter\Sheets\Jobs\RunWorkbookCommand::class,
        \Vaulter\Sheets\Jobs\RunWorkbookExchange::class,
        \Vaulter\EditorPro\Exchange\Jobs\RunDocxExchangeJob::class,
    ];

    public static function payload(?string $connection, ?string $queue, array $payload): array
    {
        $job = $payload['data']['command'] ?? null;
        if (!is_object($job) || !in_array($job::class, self::JOBS, true)
            || $payload['job'] !== \Illuminate\Queue\CallQueuedHandler::class.'@call') {
            return [];
        }
        $resolver = app(\Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver::class);
        $tenant = $resolver->current();
        if ($resolver->toDomainTenantRef() !== 'school:'.$tenant || ($job->tenantId ?? $tenant) !== $tenant) {
            throw new \LogicException('A satellite job requires its active school.');
        }
        $payload['job'] = self::class.'@call';
        $payload['data']['school'] = $tenant;
        return $payload;
    }

    protected function getCommand(array $data): object
    {
        $name = $data['commandName'] ?? null;
        if (!in_array($name, self::JOBS, true) || !is_string($data['command'] ?? null)) {
            throw new \LogicException('Invalid satellite job.');
        }
        $job = unserialize($data['command'], ['allowed_classes' => [$name]]);
        if (!$job instanceof $name || ($job->middleware ?? []) !== [] || ($job->chained ?? []) !== []
            || !\Illuminate\Support\Str::isUuid($data['school'] ?? '') || ($job->tenantId ?? $data['school']) !== $data['school']) {
            throw new \LogicException('Invalid satellite job scope.');
        }
        return $job;
    }

    protected function dispatchThroughMiddleware(\Illuminate\Contracts\Queue\Job $job, $command): mixed
    {
        $school = $job->payload()['data']['school'];
        $selection = \Tenant\Data\Context\Selection::tenant(new \Tenant\Data\Context\IsolationIdentity('school', $school),
            new \Tenant\Data\Context\ProfileRef('laravel-scoped', 1));
        return app(\Tenant\Contracts\Runtime\TenantRuntime::class)->run($selection, new \Tenant\Data\Context\Purpose('files:satellite-job'),
            function () use ($school, $job, $command) {
                $db = app(\Vaulter\Database\VaulterDatabase::class)->connection();
                $db->statement("SELECT set_config('vaulter.tenant_id', ?, false)", [$school]);
                try {
                    return parent::dispatchThroughMiddleware($job, $command);
                } finally {
                    $db->statement('RESET files.permission_drive');
                    $db->statement('RESET vaulter.tenant_id');
                }
            });
    }
}

/** The pinned recovery job uses a fixed upstream queue name. Publish it to the Files subscription. */
final class SheetsRecoveryConnector extends \Illuminate\Queue\Connectors\DatabaseConnector
{
    public function connect(array $config): \Illuminate\Queue\DatabaseQueue
    {
        return new class($this->connections->connection($config['connection'] ?? null), $config['table'],
            $config['queue'], $config['retry_after'], $config['after_commit']) extends \Illuminate\Queue\DatabaseQueue {
            public function getQueue($queue)
            {
                return parent::getQueue($queue === 'sheets-commands' ? 'sheets-exchange' : $queue);
            }
        };
    }
}

/** The persisted package row binds the original account, drive and node under Files RLS. */
final readonly class FilesWorkbookRecoveryContext implements \Vaulter\Sheets\Contracts\WorkbookRecoveryContext
{
    public function run(string $tenant, string $scope, string $actorType, string $actorId, string $node, \Closure $operation): void
    {
        $actor = new \Illuminate\Foundation\Auth\User;
        if ($actor->getMorphClass() !== $actorType || !\Illuminate\Support\Str::isUuid($actorId)
            || !\Illuminate\Support\Str::isUuid($tenant) || $tenant !== app(\Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver::class)->current()) {
            throw new \LogicException('Invalid workbook recovery scope.');
        }
        $drive = app(\Vaulter\Database\VaulterDatabase::class)->transaction(
            fn () => app(\Vaulter\Drive\Http\Support\HttpResourceResolver::class)->driveOfNode($node));
        if ($scope !== 'drive:'.$drive->id || $tenant !== (string) $drive->tenant_id) {
            throw new \LogicException('Workbook recovery drive changed.');
        }
        $actor->setKeyType('string');
        $actor->setIncrementing(false);
        $actor->forceFill(['id' => $actorId]);
        $operation(\Vaulter\Drive\Operations\DriveContext::for($drive, \Vaulter\ValueObjects\Access\Actor::user($actor), (string) \Illuminate\Support\Str::ulid()));
    }
}
