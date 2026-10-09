<?php

declare(strict_types=1);

namespace Moderation;

use Contingent\Contracts\PrescreenPort;
use Contingent\Contracts\SanctionGate;
use Contingent\Contracts\TeachingSanctionReader;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Identity\Contracts\PlatformModerationReader;
use Illuminate\Support\ServiceProvider;
use App\Runtime\RuntimeSelection;
use Moderation\Infrastructure\Composition\OwnerAdmission;
use Moderation\Application\Ports\PlatformModerationReaderAdapter;
use Moderation\Application\Ports\PrescreenPortAdapter;
use Moderation\Application\Ports\SanctionGateAdapter;
use Moderation\Application\Ports\TeachingSanctionReaderAdapter;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Queue\ModerationQueueService;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Contracts\ModerationQueue;
use Moderation\Contracts\PrescreenGate;
use Moderation\Contracts\SchoolModerationAnalyticsReader;
use Moderation\Domain\Fsm\AppealMachine;
use Moderation\Domain\Fsm\ComplaintMachine;
use Moderation\Domain\Fsm\SanctionMachine;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use Moderation\Infrastructure\Erasure\ModerationErasureHandler;
use Moderation\Infrastructure\Files\ReportAttachmentVisibility;
use Moderation\Infrastructure\Lifecycle\ModerationRetentionHoldReader;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;

final class ModerationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(abstract: PrescreenGate::class, concrete: PrescreenAdapter::class);
        $this->app->scoped(abstract: ModerationQueue::class, concrete: ModerationQueueService::class);
        $this->app->scoped(abstract: SanctionGate::class, concrete: SanctionGateAdapter::class);
        $this->app->scoped(abstract: PrescreenPort::class, concrete: PrescreenPortAdapter::class);
        $this->app->scoped(abstract: TeachingSanctionReader::class, concrete: TeachingSanctionReaderAdapter::class);
        $this->app->scoped(abstract: PlatformModerationReader::class, concrete: PlatformModerationReaderAdapter::class);
        $this->app->bind(abstract: SchoolModerationAnalyticsReader::class, concrete: Infrastructure\SchoolModerationAnalyticsEloquentReader::class);
        $this->app->scoped(abstract: ActiveComplaintReader::class, concrete: ModerationRetentionHoldReader::class);
    }

    public function boot(): void
    {
        $this->app->make(AttachmentRegistrar::class)->register(
            attachableType: Report::class,
            visibility: function () {
                OwnerAdmission::require('moderation.files.report_visibility');
                return $this->app->make(ReportAttachmentVisibility::class);
            },
        );

        $machines = $this->app->make(StateMachineRegistrar::class);
        $machines->register(subjectType: 'mod_complaint', modelClass: Report::class, edges: $this->app->make(ComplaintMachine::class)->transitions());
        $machines->register(subjectType: 'mod_sanction', modelClass: Sanction::class, edges: $this->app->make(SanctionMachine::class)->transitions());
        $machines->register(subjectType: 'mod_appeal', modelClass: Appeal::class, edges: $this->app->make(AppealMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'mod_complaint', edge: 'sanctions.report', transitionFactory: fn () => $this->app->make(ComplaintMachine::class)->creation());
        $machines->registerCreation(subjectType: 'mod_sanction', edge: 'sanctions.issue', transitionFactory: fn () => $this->app->make(SanctionMachine::class)->creation());
        $machines->registerCreation(subjectType: 'mod_appeal', edge: 'sanctions.appeal_submit', transitionFactory: fn () => $this->app->make(AppealMachine::class)->creation());

        $modulePath = dirname(__DIR__);

        if ($this->app->make(RuntimeSelection::class)->isProcess('http') && is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if ($this->app->make(RuntimeSelection::class)->isProcess('console') && is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(RetentionReaderRegistrar::class)->register(id: 'moderation.retention_hold', readerClass: ModerationRetentionHoldReader::class, factory: fn () => $this->app->make(ModerationRetentionHoldReader::class));
        $registry->registerErasure(
            contour: 'mod_host',
            handler: ModerationErasureHandler::class,
            models: [Report::class, Sanction::class, Appeal::class],
            retentionBasis: 'DP-08 §2.2: юридически значимая история модерации удерживается до истечения срока.',
        );
    }
}
