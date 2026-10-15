<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Profile\SerializePersonalArtifacts;
use AiCore\Contracts\KnowledgeRunDelta;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Infrastructure\Persistence\KnowledgeMapStoreRepository;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, RefreshDatabase::class);

function personalArtifactScope(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
}

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->world = InteractiveWorld::bind();
    $this->erasure = ErasureRequests::bind();
    $this->student = (string) Str::uuid7();
    $this->parent = (string) Str::uuid7();
    $this->discipline = (string) Str::uuid7();
    $this->world->consent($this->parent, $this->student, null, 'ai_behavior_analysis');
    $this->delta = new KnowledgeRunDelta('fractions', null, 0.25);
    // History is deliberately unconfigured: an AI-local write cannot invoke a remote PHP callback.
});

afterEach(fn () => app(TenantContext::class)->clear());

it('writes only its local aggregate with an opaque discipline reference', function (): void {
    personalArtifactScope(function (): void {
        $entry = app(KnowledgeMapStoreRepository::class)->upsert($this->student, $this->discipline, $this->delta);
        expect($entry->discipline_id)->toBe($this->discipline)->and($entry->sessions_count)->toBe(1);
        expect(KnowledgeMapEntry::query()->count())->toBe(1);
    });
});

it('refuses the next protected mutation after current owner consent is revoked', function (): void {
    personalArtifactScope(function (): void {
        $repository = app(KnowledgeMapStoreRepository::class);
        $entry = $repository->upsert($this->student, $this->discipline, $this->delta);
        $this->world->consent($this->parent, $this->student, null, 'ai_behavior_analysis', false);
        expect(fn () => $repository->upsert($this->student, $this->discipline, $this->delta))->toThrow(ValidationException::class);
        expect(KnowledgeMapEntry::query()->findOrFail($entry->id)->sessions_count)->toBe(1);
    });
});

it('rolls the local artifact mutation back with its owning transaction', function (): void {
    personalArtifactScope(function (): void {
        expect(fn () => app(SerializePersonalArtifacts::class)->synchronized($this->student, function (): void {
            app(KnowledgeMapStoreRepository::class)->upsert($this->student, $this->discipline, $this->delta);
            throw new RuntimeException('local artifact rollback');
        }))->toThrow(RuntimeException::class, 'local artifact rollback');
        expect(KnowledgeMapEntry::query()->count())->toBe(0);
    });
});

it('fails closed before mutation if the consent owner is unavailable', function (): void {
    app()->instance(ConsentService::class, new IdentityConsentService);
    personalArtifactScope(function (): void {
        expect(fn () => app(KnowledgeMapStoreRepository::class)->upsert($this->student, $this->discipline, $this->delta))->toThrow(CapabilityUnavailable::class);
        expect(KnowledgeMapEntry::query()->count())->toBe(0);
    });
});

it('blocks a protected mutation when Platform reports a pending erasure', function (): void {
    $this->erasure->request($this->student);
    personalArtifactScope(function (): void {
        expect(fn () => app(KnowledgeMapStoreRepository::class)->upsert($this->student, $this->discipline, $this->delta))->toThrow(ValidationException::class);
        expect(KnowledgeMapEntry::query()->count())->toBe(0);
    });
});
