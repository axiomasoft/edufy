<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Support;

use Closure;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

require_once __DIR__.'/ModuleQaOwnerFixture.php';
require_once __DIR__.'/KbOwnerFixture.php';

trait ModulePublicationOwnerFixture
{
    use ModuleQaOwnerFixture;

    private ?string $publicationBasePath = null;

    protected function enableModulePublicationComponent(): void
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach ([...self::QA_CAPABILITIES,
            'content.application.content.pipeline.firecontentmoduleedge.execute',
            'content.application.content.manifest.collectmoduleproductionsnapshot.collect',
            'content.application.content.manifest.collectmoduleproductionsnapshot.promptHashesForTasks',
            'content.application.content.pipeline.contentevents.publish',
            'content.application.content.pipeline.retrygenerationjob.execute',
            'content.application.content.pipeline.resolvestyleprofile.forModule',
            'content.infrastructure.pipeline.agentrunnergateway.dispatchVidJob',
            'content.infrastructure.pipeline.agentrunnergateway.runAgent',
            'content.application.content.providers.dispatchvidgenerationjob.execute',
            'content.infrastructure.knowledge.legalpublicationgateimpl.isCleared',
            'content.publication.state_changes'] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
            $catalog['capabilities'][$id]['reason'] = 'Named module publication component only; no revision-withdrawal, principal, LLM or financial acceptance.';
        }
        $path = TestResourceGuard::storageRoot().'/module-publication-'.Str::uuid7();
        mkdir($path.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $path.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($path.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->publicationBasePath = $this->app->basePath();
        $this->app->setBasePath($path);
    }

    protected function restoreModulePublicationComponent(): void
    {
        if ($this->publicationBasePath !== null) {
            $this->app->setBasePath($this->publicationBasePath);
            $this->publicationBasePath = null;
        }
    }
}

/** These named ports prove caller mechanics only. They are not live AI, entitlement or capture authority. */
final class ModulePublicationForeignFixture implements AgentTaskReader, EntitlementPort, ProductionProvenance
{
    public string $taskStatus = 'completed';

    public array $taskStatuses = [];

    public array $unattestedTasks = [];

    public array $taskReads = [];

    public ?string $grant = null;

    public bool $missingProvenance = false;

    public array $calls = [];

    public ?Closure $onRead = null;

    public function agentCreditPrice(string $agentCode): ?string
    {
        $this->read('price');

        return null;
    }

    public function taskSummaries(array $taskIds): array
    {
        $this->read('taskSummaries');

        return $this->missingProvenance ? [] : array_fill_keys($taskIds, ['agent_code' => 'named_component', 'model' => 'named-fixture-no-provider']);
    }

    public function promptHashes(array $taskIds): array
    {
        $this->read('promptHashes');

        return array_combine($taskIds, array_map(fn ($id) => hash('sha256', 'named-component:'.$id), $taskIds));
    }

    public function status(string $taskId): string
    {
        $this->taskReads[] = ['status', $taskId];
        $this->read('taskStatus');

        return $this->taskStatuses[$taskId] ?? $this->taskStatus;
    }

    public function isAttested(string $taskId): bool
    {
        $this->taskReads[] = ['attested', $taskId];
        $this->read('attested');

        return ! in_array($taskId, $this->unattestedTasks, true);
    }

    public function output(string $taskId): ?array
    {
        $this->read('output');

        return null;
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        $this->read('confirmation');

        return false;
    }

    public function isCancellable(string $taskId): bool
    {
        $this->read('cancellable');

        return false;
    }

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        $this->read('agentEnabled');

        return false;
    }

    public function creditGrant(string $schoolId): ?string
    {
        $this->read('creditGrant');

        return $this->grant;
    }

    private function read(string $method): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Foreign module fixture observed IO under SQL/FSM lock.');
        }
        $this->calls[] = $method;
        ($this->onRead ?? static fn () => null)($method);
    }
}
