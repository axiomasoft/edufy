<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntTemplate;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../../ContentStudio/support/PipelineSupport.php';
require_once __DIR__.'/../../ContentStudio/support/PublicationSupport.php';

function contentInvariantBindAudit(): void
{
    app()->instance(AuditPort::class, new class implements AuditPort
    {
        public function write(AuditRecord $record): AuditKey
        {
            return new AuditKey(id: 1, createdAt: new DateTimeImmutable);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return null;
        }
    });
}

function contentRunDetector(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), operation: $operation);
}

function contentInvariantPublishModule(CntModule $module, School $school, ?User $classifier = null): CntModule
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($module, $classifier): CntModule {
        $module = $module->fresh();
        if ($module->status !== ContentModuleStatus::QaPending) {
            throw new InvalidArgumentException('Module must be qa_pending before publication.');
        }
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: $classifier ?? User::factory()->create());

        app(PublishModule::class)->execute(moduleId: $module->id);

        return $module->fresh();
    });
}

function contentInvariantSeedTemplates(): void
{
    CntTemplate::factory()->count(3)->create();
}

function contentInvariantWalkToQaPending(School $school, CntModule $module): CntModule
{
    return walkContentModuleToQaPending(school: $school, module: $module);
}

function contentInvariantExistingAiTaskId(): string
{
    $agentId = AiAgent::query()->where('code', AgentCode::HomeworkCheck->value)->value('id');

    return AiTask::factory()->create([
        'agent_id' => $agentId,
        'agent_code' => AgentCode::HomeworkCheck->value,
    ])->id;
}
