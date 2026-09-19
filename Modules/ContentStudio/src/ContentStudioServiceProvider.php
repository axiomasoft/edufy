<?php

declare(strict_types=1);

namespace ContentStudio;

use BackedEnum;
use AiCore\Contracts\TopicResolutionPort;
use ContentStudio\Application\Knowledge\IsPretrainingSatisfied;
use ContentStudio\Application\Knowledge\KbCandidateQuery;
use ContentStudio\Application\Knowledge\KbResolver;
use ContentStudio\Application\Knowledge\RecordPretrainingCompletion;
use ContentStudio\Application\Knowledge\ResolveTopicByKey;
use ContentStudio\Contracts\PretrainingGate;
use ContentStudio\Application\Knowledge\Legal\KbSourceLegalStateChanges;
use ContentStudio\Application\Knowledge\Publication\KbEntryStateChanges;
use ContentStudio\Application\Knowledge\Publication\KbPublishContext;
use ContentStudio\Application\Knowledge\Publication\KbSubmitPrescreenContext;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Knowledge\CachedKbResolver;
use ContentStudio\Infrastructure\Knowledge\KbCacheInvalidator;
use ContentStudio\Infrastructure\Knowledge\KbCacheKey;
use ContentStudio\Infrastructure\Knowledge\LegalPublicationGateImpl;
use ContentStudio\Application\Lifecycle\RetentionHandler;
use ContentStudio\Infrastructure\Knowledge\TopicResolutionAdapter;
use ContentStudio\Application\Lifecycle\ErasureHandler;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Infrastructure\StateMachine\StateMachineRegistry;
use ContentStudio\Infrastructure\Moderation\KbPrescreenAdapter;
use ContentStudio\Infrastructure\StateMachine\KbEntryStatusMachine;
use ContentStudio\Infrastructure\StateMachine\KbSourceLegalMachine;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\NamedStateCarrier;
use Platform\Contracts\StateMachinePort;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class ContentStudioServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(KbCacheKey::class);
        $this->app->singleton(KbCacheInvalidator::class);
        $this->app->singleton(KbCandidateQuery::class);
        $this->app->singleton(KbResolver::class);
        $this->app->scoped(
            abstract: KbResolverPort::class,
            concrete: fn ($app): CachedKbResolver => new CachedKbResolver(
                inner: $app->make(KbResolver::class),
                cache: $app->make(Repository::class),
                keys: $app->make(KbCacheKey::class),
            ),
        );
        $this->app->scoped(abstract: LegalPublicationGate::class, concrete: LegalPublicationGateImpl::class);
        $this->app->scoped(abstract: ResolveTopicByKey::class, concrete: ResolveTopicByKey::class);
        $this->app->scoped(abstract: TopicResolutionPort::class, concrete: TopicResolutionAdapter::class);
        $this->app->scoped(abstract: PretrainingGate::class, concrete: IsPretrainingSatisfied::class);
        $this->app->scoped(abstract: RecordPretrainingCompletion::class, concrete: RecordPretrainingCompletion::class);
        $this->app->scoped(abstract: KbPrescreenAdapter::class);
        $this->app->scoped(abstract: KbSubmitPrescreenContext::class);
        $this->app->scoped(abstract: KbPublishContext::class);
    }

    public function boot(): void
    {
        $modulePath = dirname(__DIR__);

        Relation::morphMap([
            'org_schools' => School::class,
            'org_classes' => SchoolClass::class,
        ]);

        KbEntry::saved(function (KbEntry $entry): void {
            if ($entry->status === KbEntryStatus::Published || $entry->getOriginal('status') === KbEntryStatus::Published->value) {
                app(KbCacheInvalidator::class)->touchTopic(topicId: $entry->topic_id);
            }
        });
        KbEntry::deleted(function (KbEntry $entry): void {
            if ($entry->status === KbEntryStatus::Published) {
                app(KbCacheInvalidator::class)->touchTopic(topicId: $entry->topic_id);
            }
        });

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $machines = $this->app->make(StateMachinePort::class);
        $stateChanges = $this->app->make(KbSourceLegalStateChanges::class);
        $entryStateChanges = $this->app->make(KbEntryStateChanges::class);
        $machines->register(
            subjectType: 'kb_source',
            modelClass: KbSource::class,
            edges: $this->app->make(KbSourceLegalMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['legal_status', 'legal_reviewed_by', 'legal_reviewed_at', 'legal_review_notes', 'public_domain_basis', 'license_basis'],
                read: static function (array $snapshot): string {
                    $status = $snapshot['legal_status'];

                    return $status instanceof BackedEnum ? $status->value : (string) $status;
                },
                changes: static fn (string $target, array $payload): array => $stateChanges->apply(target: $target, payload: $payload),
            ),
        );
        RetentionHandler::register(registry: $this->app->make(DataLifecycleRegistry::class));
        $this->app->make(StateMachineRegistry::class)->registerStatusWriteBypass(
            class: ErasureHandler::class,
            method: 'erase',
        );

        $machines->register(
            subjectType: 'kb_entry',
            modelClass: KbEntry::class,
            edges: $this->app->make(KbEntryStatusMachine::class)->transitions(),
            carrier: new NamedStateCarrier(
                fields: ['status', 'moderated_by', 'moderated_at', 'version'],
                read: static function (array $snapshot): string {
                    $status = $snapshot['status'];

                    return $status instanceof BackedEnum ? $status->value : (string) $status;
                },
                changes: static fn (string $target, array $payload): array => $entryStateChanges->apply(target: $target, payload: $payload),
            ),
        );
    }
}
