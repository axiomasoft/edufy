<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Support;

use Closure;
use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Actual Content runtime/relational schema. Identity accounts are separately committed K1 fixtures. */
trait KbOwnerFixture
{
    use CommittedDatabase;

    private ?string $kbProductionBasePath = null;

    protected function connectKbOwner(): void
    {
        OwnerRuntimeFixture::connect();
        $this->app->instance(ScopeLevelRegistry::class, new KbScopeLevelsFixture);
    }

    protected function restoreKbOwner(): void
    {
        $this->restoreKbProductionCapabilities();
        OwnerRuntimeFixture::restore();
    }

    /** Explicit component configuration, never publication authority or a production catalog mutation. */
    protected function enableKbComponentCapabilities(array $additionalIds = []): void
    {
        if ($this->kbProductionBasePath !== null) {
            throw new LogicException('KB component capabilities are already configured.');
        }
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach ([...KbComponentCapabilities::IDS, ...$additionalIds] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
            $catalog['capabilities'][$id]['reason'] = 'Named KB component fixture only; revision-withdrawal acceptance and production authority remain open.';
        }
        $temporary = TestResourceGuard::storageRoot().'/kb-component-'.Str::uuid7();
        mkdir($temporary.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $temporary.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->kbProductionBasePath = $this->app->basePath();
        $this->app->setBasePath($temporary);
    }

    protected function restoreKbProductionCapabilities(): void
    {
        if ($this->kbProductionBasePath !== null) {
            $this->app->setBasePath($this->kbProductionBasePath);
            $this->kbProductionBasePath = null;
        }
    }
}

/** Owning positive fixture: actual named publication, with explicit Moderation port fixture, never invented legacy custody. */
function publishKbOwnerEntry(array $attributes, ?string $moderator = null, ?string $schoolId = null): KbEntry
{
    $school = match ($attributes['scope_type'] ?? null) {
        'org_schools' => $attributes['scope_id'],
        'org_classes' => $schoolId ?? throw new LogicException('A class publication fixture requires its explicit school.'),
        default => null,
    };

    return app(TenantContext::class)->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), function () use ($attributes, $moderator): KbEntry {
        $entry = KbEntry::factory()->create($attributes);
        $moderator ??= $entry->created_by;
        app(SubmitEntry::class)->execute($entry->id, $entry->created_by);
        app(PublishEntry::class)->execute($entry->id, $moderator, ['moderated_by' => $moderator, 'moderated_at' => now()->toIso8601String()]);

        return $entry->refresh();
    });
}

/** Named School port fixture; lookup is remote IO at publication, never an SQL-lock collaborator. */
final readonly class KbClassDirectoryFixture implements ClassDirectory
{
    public function __construct(private array $schools) {}

    public function schoolIdOfClass(string $classId): ?string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('ClassDirectory fixture observed IO under SQL transaction.');
        }

        return $this->schools[$classId] ?? null;
    }
}

/** Exact component admissions under test; unrelated service capabilities retain their production values. */
final class KbComponentCapabilities
{
    public const array SOURCE_LEGAL_IDS = [
        'content.application.knowledge.legal.approvesource.execute',
        'content.application.knowledge.legal.rejectsource.execute',
        'content.application.knowledge.legal.reopensource.execute',
        'content.application.knowledge.legal.submitforlegalreview.execute',
    ];

    public const array IDS = [
        'content.infrastructure.moderation.kbprescreenadapter.screen',
        'content.application.knowledge.kbresolver.resolve',
        'content.application.knowledge.publication.publishentry.execute',
        'content.application.knowledge.publication.rejectentry.execute',
        'content.application.knowledge.publication.archiveentry.execute',
        'content.application.knowledge.publication.submitentry.execute',
        'content.infrastructure.knowledge.legalpublicationgateimpl.isCleared',
        'content.infrastructure.knowledge.cachedkbresolver.resolve',
        'content.infrastructure.knowledge.kbcacheinvalidator.touchTopic',
        'content.application.knowledge.publication.publicationguards.canPublish',
        'content.application.knowledge.publication.kbentrypublicationactions.preparePublish',
        'content.application.knowledge.kbcandidatequery.publishedForTopic',
    ];
}

/** Read fixture over the real audit carrier with the standard tenant scope. */
#[Table(name: 'carrier_audit')]
final class KbAuditReadFixture extends Model
{
    use BelongsToTenant;

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }
}

/** Named Platform port fixture; no Platform provider/data enters Content. */
final class KbScopeLevelsFixture implements ScopeLevelRegistry
{
    public bool $network = false;

    public function activeLevelsFor(string $resolver): array
    {
        $levels = [new ScopeLevelDescriptor('platform', 0, null), new ScopeLevelDescriptor('region', 10, 'org_regions'),
            new ScopeLevelDescriptor('school', 20, 'org_schools'), new ScopeLevelDescriptor('class', 30, 'org_classes')];
        if ($this->network) {
            $levels[] = new ScopeLevelDescriptor('network', 15, 'org_school_networks');
        }

        return $levels;
    }
}

/** Named external Moderation port fixture; asserts IO is outside SQL; no real LLM claim. */
final class KbPrescreenFixture implements PublicationPrescreen
{
    public array $calls = [];

    public array $statusCalls = [];

    public array $results = [];

    private array $commandRevisions = [];

    public ?Closure $onRequest = null;

    public ?Closure $onStatus = null;

    public function request(array $request, string $operationId): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Fixture observed IO under SQL transaction.');
        }
        $this->calls[] = [$request, $operationId];
        if (! isset($this->results[$operationId])) {
            foreach ($this->calls as [$priorRequest, $priorOperation]) {
                if ($priorOperation !== $operationId && $priorRequest === $request && isset($this->results[$priorOperation])) {
                    // A new confirmation operation reads the same owning object verdict, never dispatches a new gate.
                    $this->results[$operationId] = $this->results[$priorOperation];
                    break;
                }
            }
        }
        $this->results[$operationId] ??= [
            'prescreen_id' => (string) Str::uuid7(), 'verdict' => 'allowed', 'status' => 'active', 'complete' => true,
            'current' => true, 'object_revision' => $request['object_revision'], 'policy_version' => 1,
            'revision' => 1, 'held_id' => null, 'reasons' => [],
        ];

        if (isset($this->commandRevisions[$operationId]) && $this->commandRevisions[$operationId] !== $this->results[$operationId]['revision']) {
            throw new CapabilityUnavailable('moderation.prescreen.request', 'moderation', 'wire:forbidden:not_applied');
        }
        $result = $this->onRequest === null ? $this->results[$operationId] : ($this->onRequest)($request, $operationId, $this->results[$operationId]);
        $this->commandRevisions[$operationId] ??= $result['revision'];

        return $this->results[$operationId] = $result;
    }

    public function status(string $prescreenId, ?string $schoolId): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Fixture observed status IO under SQL transaction.');
        }
        $this->statusCalls[] = [$prescreenId, $schoolId];
        foreach ($this->results as $result) {
            if ($result['prescreen_id'] === $prescreenId) {
                $result = array_diff_key($result, ['content_out' => true]);

                return $this->onStatus === null ? $result : ($this->onStatus)($result);
            }
        }
        throw new LogicException('Unknown fixture verdict.');
    }
}
