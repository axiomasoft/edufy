<?php

declare(strict_types=1);

namespace Showcase;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Showcase\Application\Ports\Commerce\SchoolStorefrontPort;
use Showcase\Application\Ports\Community\NewsFeed;
use Showcase\Application\Ports\Community\SocialPort;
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
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Infrastructure\Clients\Commerce\HttpSchoolStorefrontClient;
use Showcase\Infrastructure\Clients\Community\HttpPublicPosts;
use Showcase\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Showcase\Infrastructure\Clients\School\HttpEnrollmentService;
use Showcase\Infrastructure\Clients\School\HttpSchoolMembershipReader;
use Showcase\Infrastructure\Erasure\ShowcaseErasureHandler;
use Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy;
use Showcase\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Showcase\Infrastructure\Tenancy\ShowcaseTenantSqlCarrierRule;
use Showcase\Infrastructure\Unavailable\Domain\UnavailablePublicSchoolCardOwnerPort;
use Showcase\Infrastructure\Unavailable\PlatformTombstoneRetention;

final class ShowcaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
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
            getenv('PUBLIC_COMMERCE_ACTOR_ID') ?: null,
            getenv('PUBLIC_COMMERCE_ACTOR_CREDENTIAL') ?: null,
        ));
        $this->app->bind(SchoolMembershipReader::class, fn (): SchoolMembershipReader => new HttpSchoolMembershipReader(
            $this->schoolClient(), $this->app->make(TenantContext::class),
        ));
        $this->app->bind(abstract: ShowcaseWriterContract::class, concrete: ShowcaseWriter::class);
        $this->app->bind(abstract: EnrollmentFunnelReader::class, concrete: Infrastructure\EnrollmentFunnelEloquentReader::class);
    }

    public function boot(): void
    {
        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new ShowcaseTenantSqlCarrierRule);
        $machines = $this->app->make(StateMachineRegistrar::class);
        $machine = $this->app->make(Domain\Fsm\EnrollmentRequestMachine::class);
        $machines->register(
            subjectType: 'enrollment_request',
            modelClass: EnrollmentRequest::class,
            edges: $machine->transitions(),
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

        $modulePath = dirname(__DIR__);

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

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 4).'/contracts';
    }
}
