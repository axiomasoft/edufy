<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Ai;

use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Auth\User;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Connectors\DatabaseConnector;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Str;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Http\Support\HttpResourceResolver;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Exchange\Jobs\RunDocxExchangeJob;
use Vaulter\Sheets\Contracts\WorkbookRecoveryContext;
use Vaulter\Sheets\Jobs\RunWorkbookCommand;
use Vaulter\Sheets\Jobs\RunWorkbookExchange;
use Vaulter\ValueObjects\Access\Actor;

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
final class SatelliteQueueHandler extends CallQueuedHandler
{
    private const array JOBS = [
        ResumeOfficeRun::class,
        RunWorkbookCommand::class,
        RunWorkbookExchange::class,
        RunDocxExchangeJob::class,
    ];

    public static function payload(?string $connection, ?string $queue, array $payload): array
    {
        $job = $payload['data']['command'] ?? null;
        if (! is_object($job) || ! in_array($job::class, self::JOBS, true)
            || $payload['job'] !== CallQueuedHandler::class.'@call') {
            return [];
        }
        $resolver = app(EdufyVaulterTenantResolver::class);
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
        if (! in_array($name, self::JOBS, true) || ! is_string($data['command'] ?? null)) {
            throw new \LogicException('Invalid satellite job.');
        }
        $job = unserialize($data['command'], ['allowed_classes' => [$name]]);
        if (! $job instanceof $name || ($job->middleware ?? []) !== [] || ($job->chained ?? []) !== []
            || ! Str::isUuid($data['school'] ?? '') || ($job->tenantId ?? $data['school']) !== $data['school']) {
            throw new \LogicException('Invalid satellite job scope.');
        }

        return $job;
    }

    protected function dispatchThroughMiddleware(Job $job, $command): mixed
    {
        $school = $job->payload()['data']['school'];
        $selection = Selection::tenant(new IsolationIdentity('school', $school),
            new ProfileRef('laravel-scoped', 1));

        return app(TenantRuntime::class)->run($selection, new Purpose('files:satellite-job'),
            fn () => app(EdufyVaulterTenantResolver::class)->withinSchoolSession(
                fn () => parent::dispatchThroughMiddleware($job, $command)));
    }
}

/** The pinned recovery job uses a fixed upstream queue name. Publish it to the Files subscription. */
final class SheetsRecoveryConnector extends DatabaseConnector
{
    public function connect(array $config): DatabaseQueue
    {
        return new class($this->connections->connection($config['connection'] ?? null), $config['table'], $config['queue'], $config['retry_after'], $config['after_commit']) extends DatabaseQueue
        {
            public function getQueue($queue)
            {
                return parent::getQueue($queue === 'sheets-commands' ? 'sheets-exchange' : $queue);
            }
        };
    }
}

/** The persisted package row binds the original account, drive and node under Files RLS. */
final readonly class FilesWorkbookRecoveryContext implements WorkbookRecoveryContext
{
    public function run(string $tenant, string $scope, string $actorType, string $actorId, string $node, \Closure $operation): void
    {
        $actor = new User;
        if ($actor->getMorphClass() !== $actorType || ! Str::isUuid($actorId)
            || ! Str::isUuid($tenant) || $tenant !== app(EdufyVaulterTenantResolver::class)->current()) {
            throw new \LogicException('Invalid workbook recovery scope.');
        }
        $drive = app(VaulterDatabase::class)->transaction(
            fn () => app(HttpResourceResolver::class)->driveOfNode($node));
        if ($scope !== 'drive:'.$drive->id || $tenant !== (string) $drive->tenant_id) {
            throw new \LogicException('Workbook recovery drive changed.');
        }
        $actor->setKeyType('string');
        $actor->setIncrementing(false);
        $actor->forceFill(['id' => $actorId]);
        $operation(DriveContext::for($drive, Actor::user($actor), (string) Str::ulid()));
    }
}
