<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Providers;

use Closure;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Showcase\Application\Enrollment\ActivateRequest;
use Showcase\Application\Enrollment\ApproveRequest;
use Showcase\Application\Ports\Commerce\SchoolStorefrontPort;
use Showcase\Application\Ports\Community\NewsFeed;
use Showcase\Application\Ports\Community\SocialPort;
use Showcase\Application\Ports\Files\CrmVaultPort;
use Showcase\Application\Ports\Identity\ParentRelationshipReader;
use Showcase\Application\Ports\Platform\DataLifecycleRegistry;
use Showcase\Application\Ports\Platform\TombstoneRetention;
use Showcase\Application\Ports\School\EnrollmentService;
use Showcase\Application\Ports\School\SchoolMembershipReader;
use Showcase\Application\ShowcaseWriteGuard;
use Showcase\Application\ShowcaseWriter;
use Showcase\Contracts\EnrollmentFunnelReader;
use Showcase\Contracts\PublicSchoolCardOwnerPort;
use Showcase\Contracts\ShowcaseWriter as ShowcaseWriterContract;
use Showcase\Domain\Fsm\EnrollmentRequestMachine;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Infrastructure\Clients\Commerce\HttpSchoolStorefrontClient;
use Showcase\Infrastructure\Clients\Community\HttpPublicPosts;
use Showcase\Infrastructure\Clients\Files\HttpCrmVaultClient;
use Showcase\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Showcase\Infrastructure\Clients\School\HttpEnrollmentService;
use Showcase\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Showcase\Infrastructure\EnrollmentFunnelEloquentReader;
use Showcase\Infrastructure\Erasure\ShowcaseErasureHandler;
use Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy;
use Showcase\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Showcase\Infrastructure\Tenancy\ShowcaseTenantSqlCarrierRule;
use Showcase\Infrastructure\Unavailable\Domain\UnavailablePublicSchoolCardOwnerPort;
use Showcase\Infrastructure\Unavailable\PlatformTombstoneRetention;

abstract class ShowcaseServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->bind(CrmVaultPort::class, fn (): CrmVaultPort => new HttpCrmVaultClient(
            fn (): WireClient => $this->ownerClient('files'),
            $this->app->make(TenantContext::class),
            fn (string $schoolId, string $actorId): ?string => $this->app->bound('public.crm.files_actor_credential')
                ? ($this->app->make('public.crm.files_actor_credential'))($schoolId, $actorId)
                : ($this->app->runningInConsole() || ! $this->app->bound('request')
                    ? null
                    : $this->app['request']->header('X-Files-Actor-Credential')),
        ));
        $this->app->scoped(ApproveRequest::class, fn (): ApproveRequest => new ApproveRequest(
            $this->app->make(ShowcaseWriterContract::class),
            fn (): SchoolMembershipReader => $this->app->make(SchoolMembershipReader::class),
        ));
        $this->registerCrmEvent();
        // The saga resolves its School port after recording activation custody and securing the vault folder.
        $this->app->when(ActivateRequest::class)->needs('$enrollments')
            ->give(fn (): Closure => fn (): EnrollmentService => $this->app->make(EnrollmentService::class));
        $this->app->bind(EnrollmentService::class, fn (): EnrollmentService => new HttpEnrollmentService(
            $this->schoolClient(), $this->app->make(TenantContext::class),
            static fn (string $schoolId, ?string $operationId = null): CallContext => new CallContext(
                operationId: $operationId ?? CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => 'school',
                    'owner' => 'school',
                    'id' => $schoolId,
                    'purpose' => 'enrollment.activate',
                ],
            ),
        ));
        foreach ([SocialPort::class, NewsFeed::class] as $port) {
            $this->app->bind($port, fn (): HttpPublicPosts => new HttpPublicPosts(
                $this->ownerClient('community'), $this->app->make(TenantContext::class),
            ));
        }
        $this->app->bind(SchoolStorefrontPort::class, fn (): SchoolStorefrontPort => new HttpSchoolStorefrontClient(
            fn (): WireClient => $this->ownerClient('commerce'),
            $this->app->make(TenantContext::class),
        ));
        $this->app->bind(SchoolMembershipReader::class, fn (): SchoolMembershipReader => new HttpSchoolMembershipReader(
            $this->schoolClient(), $this->app->make(TenantContext::class),
        ));
        $this->app->bind(abstract: ShowcaseWriterContract::class, concrete: ShowcaseWriter::class);
        $this->app->bind(abstract: EnrollmentFunnelReader::class, concrete: EnrollmentFunnelEloquentReader::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('edufy:outbox:sweep')->everyMinute()->withoutOverlapping();
            $schedule->call(static fn () => app(ActivateRequest::class)->resumePending())
                ->name('showcase:resume-enrollment-activations')->everyMinute()->withoutOverlapping();
        });

        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new ShowcaseTenantSqlCarrierRule);
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machine = $this->app->make(EnrollmentRequestMachine::class);
        $machines->register(
            subjectType: 'enrollment_request',
            modelClass: EnrollmentRequest::class,
            edges: array_map($this->withCrmApproval(...), $machine->transitions()),
        );
        $machines->registerCreation(
            subjectType: 'enrollment_request',
            edge: 'enrollment.request',
            transitionFactory: fn () => $machine->requestCreation(),
        );
        $machines->registerCreation(
            subjectType: 'enrollment_request',
            edge: 'enrollment.register',
            transitionFactory: fn () => $machine->registerCreation(),
        );
        $machines->registerStatusWriteBypass(
            class: ShowcaseWriter::class,
            method: 'finalizeActivation',
        );

        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(
                fn (string $sql) => $this->app->make(ShowcaseWriteGuard::class)->check(sql: $sql, connection: $event->connection),
            );
        });

        $modulePath = dirname(__DIR__, 3);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $this->loadViewsFrom($modulePath.'/resources/views', 'showcase');

        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->register(model: EnrollmentRequest::class, policy: EnrollmentRequestRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'pub_host',
            handler: ShowcaseErasureHandler::class,
            models: [EnrollmentRequest::class],
        );
    }

    private function withCrmApproval(NamedTransition $edge): NamedTransition
    {
        if ($edge->name !== 'enrollment.approve') {
            return $edge;
        }

        // The CRM approval path uses a fresh School decision gathered before the state machine locks the row.
        // Leave the existing capability-gated policy in charge when the writer is invoked directly.
        $prepared = static fn (?string $actorId, array $request): ?bool => app()->resolved(ApproveRequest::class)
            ? app(ApproveRequest::class)->preparedAuthorization($actorId, $request['id'], $request['school_id']) : null;

        return new NamedTransition(
            name: $edge->name, from: $edge->from, to: $edge->to,
            guard: $edge->guard,
            policy: static function (?string $actorId, array $request, array $payload) use ($edge, $prepared): bool {
                $allowed = $prepared($actorId, $request);
                if ($allowed === null) {
                    return ($edge->policy)($actorId, $request, $payload);
                }
                ServiceCatalog::requireCapability('public.showcase.enrollment_authorization');

                return $allowed;
            },
            action: $edge->action,
            after: static fn (array $request) => ApproveRequest::pinSaga($request['id'], $request['school_id']),
        );
    }

    private function registerCrmEvent(): void
    {
        // The v1 event schema owns the payload. This supplies carrier routing metadata.
        $definition = [
            'name' => ActivateRequest::EVENT, 'schema_version' => 1, 'owner_module' => 'Showcase',
            'class' => DomainEvent::class, 'payload_fields' => [], 'emitters' => [],
            'subscribers' => ['school.crm_document_bridge', 'commerce.crm_enrollment_orders'],
            'cancellable' => false, 'status' => 'active', 'deprecated_since' => null, 'replaced_by' => null,
            'scope' => 'school',
        ];
        $this->app->extend(EventRegistry::class, fn (EventRegistry $base): EventRegistry => new readonly class($base, $definition) implements EventRegistry
        {
            public function __construct(private EventRegistry $base, private array $definition) {}

            public function all(): array
            {
                return [...$this->base->all(), $this->definition];
            }

            public function definition(string $name, int $version): array
            {
                return $name === ActivateRequest::EVENT && $version === 1
                    ? $this->definition
                    : $this->base->definition($name, $version);
            }

            public function validate(DomainEvent $event): array
            {
                return $this->base->validate($event);
            }

            public function subscriber(string $consumerKey): callable
            {
                return $this->base->subscriber($consumerKey);
            }
        });
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(ParentRelationshipReader::class, fn (): ParentRelationshipReader => new HttpParentRelationshipReader($this->ownerClient('identity'), static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose])));
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(TombstoneRetention::class, PlatformTombstoneRetention::class);
        $this->app->bind(PublicSchoolCardOwnerPort::class, UnavailablePublicSchoolCardOwnerPort::class);
    }

    private function schoolClient(): WireClient
    {
        return $this->ownerClient('school');
    }

    private function ownerClient(string $owner): WireClient
    {
        $url = getenv('PUBLIC_'.strtoupper($owner).'_URL');
        $credential = getenv('PUBLIC_'.strtoupper($owner).'_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($credential) || strlen($credential) < 32) {
            throw new CapabilityUnavailable(match ($owner) {
                'school' => 'public.school.school_membership_reader',
                'identity' => 'public.identity.guardianship.read',
                'commerce' => 'public.commerce.school_storefront',
                'files' => 'files.crm_vault.ensure_folder',
                default => 'public.community.public_posts',
            }, $owner, 'wire:unconfigured');
        }

        return new WireClient(new ContractCatalog($this->contractsDir()), new OwnerEndpoint(
            'public', $owner, $url, $credential, ! $this->app->environment('production'),
        ));
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 6).'/contracts';
    }
}
