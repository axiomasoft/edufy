<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Manifest;

use ContentStudio\Application\Content\Publication\ModuleMaterialQa;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Domain\Content\Enums\HumanContributionRole;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Domain\Content\ValueObjects\ProductionManifest;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CollectModuleProductionSnapshot
{
    public const string DISCLOSURE_TEXT = 'Контент создан с применением технологий искусственного интеллекта.';

    public function __construct(private TenantContext $tenant) {}

    public function collect(string $moduleId, ?DateTimeImmutable $builtAt = null): ProductionManifest
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.manifest.collectmoduleproductionsnapshot.collect', 'content');
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Production provenance IO requires no caller transaction.');
        }
        $module = CntModule::query()->whereKey($moduleId)->firstOrFail();
        $builtAt ??= new DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $scripts = CntScript::query()->where('module_id', $moduleId)->orderBy('version')->get();
        $storyboards = VidStoryboard::query()->where('module_id', $moduleId)->get();
        $jobs = VidGenerationJob::query()->where('module_id', $moduleId)->get();
        $qaReview = app(ModuleMaterialQa::class)->currentApproved($moduleId);

        $taskIds = $this->collectTaskIds(scripts: $scripts, storyboards: $storyboards, jobs: $jobs);
        /** @var Collection<string, array{agent_code: ?string, model: ?string}> $tasks */
        $tasks = collect(app(ProductionProvenance::class)->taskSummaries($taskIds));
        foreach ($taskIds as $taskId) {
            if (! is_array($tasks->get($taskId)) || ! is_string($tasks->get($taskId)['model'] ?? null)) {
                throw new CapabilityUnavailable('content.ai.production_provenance', 'ai', 'missing_task_provenance');
            }
        }
        $payloadHashes = $this->promptHashesForTasks(taskIds: $taskIds);

        $models = $this->collectModels(jobs: $jobs, tasks: $tasks);
        $aiTaskRefs = $this->collectAiTaskRefs(taskIds: $taskIds, tasks: $tasks, payloadHashes: $payloadHashes);
        $humanContributions = $this->collectHumanContributions(
            module: $module,
            scripts: $scripts,
            storyboards: $storyboards,
            qaReview: $qaReview,
        );

        $aiGenerated = $jobs->isNotEmpty() || $taskIds !== [];

        return new ProductionManifest(
            schemaVersion: ProductionManifest::CURRENT_SCHEMA_VERSION,
            aiGenerated: $aiGenerated,
            disclosureText: self::DISCLOSURE_TEXT,
            models: $models,
            aiTaskRefs: $aiTaskRefs,
            humanContributions: $humanContributions,
            builtAt: $builtAt,
        );
    }

    /**
     * @param  Collection<int, CntScript>  $scripts
     * @param  Collection<int, VidStoryboard>  $storyboards
     * @param  Collection<int, VidGenerationJob>  $jobs
     * @return list<string>
     */
    private function collectTaskIds(Collection $scripts, Collection $storyboards, Collection $jobs): array
    {
        $ids = [];
        foreach ($scripts as $script) {
            if ($script->ai_task_id !== null) {
                $ids[] = $script->ai_task_id;
            }
        }

        foreach ($storyboards as $storyboard) {
            if ($storyboard->ai_task_id !== null) {
                $ids[] = $storyboard->ai_task_id;
            }
        }

        foreach ($jobs as $job) {
            $ids[] = $job->ai_task_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $taskIds
     * @return array<string, string>
     */
    private function promptHashesForTasks(array $taskIds): array
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.manifest.collectmoduleproductionsnapshot.promptHashesForTasks', 'content');
        if ($taskIds === []) {
            return [];
        }

        $hashes = app(ProductionProvenance::class)->promptHashes($taskIds);

        foreach ($taskIds as $taskId) {
            if (! is_string($hashes[$taskId] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $hashes[$taskId]) !== 1) {
                throw new CapabilityUnavailable('content.ai.production_provenance', 'ai', 'missing_prompt_hash');
            }
        }

        return $hashes;
    }

    /**
     * @param  Collection<int, VidGenerationJob>  $jobs
     * @param  Collection<string, array{agent_code: ?string, model: ?string}>  $tasks
     * @return list<array{provider_adapter: string, model: string, version: string, job_type: string}>
     */
    private function collectModels(Collection $jobs, Collection $tasks): array
    {
        $models = [];
        $seen = [];

        foreach ($jobs as $job) {
            $task = $tasks->get($job->ai_task_id);
            if ($task === null) {
                $modelName = 'unknown';
                $version = 'unknown';
            } else {
                $modelName = $task['model'] ?? $task['agent_code'] ?? 'unknown';
                $version = $task['agent_code'] ?? 'unknown';
            }
            $key = implode('|', [$job->provider_adapter, $modelName, $version, $job->job_type->value]);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $models[] = [
                'provider_adapter' => $job->provider_adapter,
                'model' => $modelName,
                'version' => $version,
                'job_type' => $job->job_type->value,
            ];
        }

        return $models;
    }

    /**
     * @param  list<string>  $taskIds
     * @param  Collection<string, array{agent_code: ?string, model: ?string}>  $tasks
     * @param  array<string, string>  $payloadHashes
     * @return list<array{ai_task_id: string, prompt_hash: string, agent_code: string|null, model: string|null}>
     */
    private function collectAiTaskRefs(array $taskIds, Collection $tasks, array $payloadHashes): array
    {
        $refs = [];
        foreach ($taskIds as $taskId) {
            $task = $tasks->get($taskId);
            $refs[] = [
                'ai_task_id' => $taskId,
                'prompt_hash' => $payloadHashes[$taskId],
                'agent_code' => $task['agent_code'] ?? null,
                'model' => $task['model'] ?? null,
            ];
        }

        return $refs;
    }

    /**
     * @param  Collection<int, CntScript>  $scripts
     * @param  Collection<int, VidStoryboard>  $storyboards
     * @return list<array{role: string, user_id: string, at: string}>
     */
    private function collectHumanContributions(
        CntModule $module,
        Collection $scripts,
        Collection $storyboards,
        ?CntQaReview $qaReview,
    ): array {
        $contributions = [];

        foreach ($scripts as $script) {
            if ($script->approved_by === null) {
                continue;
            }

            $contributions[] = [
                'role' => HumanContributionRole::ScriptApprover->value,
                'user_id' => $script->approved_by,
                'at' => $script->updated_at->toIso8601String(),
            ];
        }

        foreach ($storyboards as $storyboard) {
            if ($storyboard->approved_by === null) {
                continue;
            }

            $contributions[] = [
                'role' => HumanContributionRole::StoryboardApprover->value,
                'user_id' => $storyboard->approved_by,
                'at' => $storyboard->updated_at->toIso8601String(),
            ];
        }

        if ($qaReview !== null) {
            $contributions[] = [
                'role' => HumanContributionRole::QaReviewer->value,
                'user_id' => $qaReview->reviewed_by,
                'at' => $qaReview->reviewed_at->toIso8601String(),
            ];
        }

        if ($module->age_rated_by !== null && $module->age_rated_at !== null) {
            $contributions[] = [
                'role' => HumanContributionRole::AgeClassifier->value,
                'user_id' => $module->age_rated_by,
                'at' => $module->age_rated_at->toIso8601String(),
            ];
        }

        return $contributions;
    }
}
