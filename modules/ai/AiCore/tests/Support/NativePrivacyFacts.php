<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Ports\Identity\ConsentHistory;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Auth\Access\AuthorizationException;

/** Named owner answers for AI component tests, never an Identity authorizer or Platform scheduler. */
final class NativePrivacyFacts
{
    public const array LOCAL_CAPABILITIES = [
        'ai.application.profile.consentexclusionreview.queue',
        'ai.application.profile.consentexclusionreview.pending',
        'ai.application.profile.consentexclusionreview.resolve',
        'ai.application.profile.consentexclusionreview.overdue',
        'ai.application.profile.consentexclusionreview.targets',
        'ai.infrastructure.erasure.aierasurehandler.erase',
    ];

    /** @var list<ConsentRecord> Explicit Identity history answers; repeated delivery retains the same record ID. */
    public array $episodes = [];

    /** @var array<string, list<array{id: string, requested_at: string}>> contour|student => explicit Platform requests. */
    public array $requests = [];

    /** @var array<string, string> contour|actor => current owner role */
    public array $roles = [];

    /** @var array<string, string> model|row => lawful hold reason */
    public array $holds = [];

    /** @param list<string> $schools Explicit traversal facts; no foreign school discovery. */
    public function __construct(public array $schools = []) {}

    public function bind(): void
    {
        $history = \Mockery::mock(ConsentHistory::class);
        $history->shouldReceive('revocations')->andReturnUsing(fn (string $studentId, string $type, ?string $schoolId): array => array_values(array_filter(
            $this->episodes, fn (ConsentRecord $record): bool => $record->studentId === $studentId && $record->type === $type && $record->schoolId === $schoolId,
        )));
        app()->instance(ConsentHistory::class, $history);
        $erasure = \Mockery::mock(ErasureReviewSource::class);
        $erasure->shouldReceive('requests')->andReturnUsing(fn (string $studentId): array => $this->requests[(app(TenantContext::class)->key()->storedId() ?? 'platform').'|'.$studentId] ?? []);
        app()->instance(ErasureReviewSource::class, $erasure);
        $authority = \Mockery::mock(PrivacyReviewAuthority::class);
        $authority->shouldReceive('authorize')->andReturnUsing(function (string $actorId, bool $platformOnly = false): string {
            $key = app(TenantContext::class)->key();
            $role = $this->roles[($key->storedId() ?? 'platform').'|'.$actorId] ?? null;
            if ($role === null || ($platformOnly && ! app(TenantContext::class)->isPlatform())) {
                throw new AuthorizationException('Named current owner fact denies privacy review.');
            }

            return $role;
        });
        app()->instance(PrivacyReviewAuthority::class, $authority);
        $holds = \Mockery::mock(RetentionHoldFacts::class);
        $holds->shouldReceive('skipReason')->andReturnUsing(fn (string $modelClass, string $rowId): ?string => $this->holds[$modelClass.'|'.$rowId] ?? null);
        app()->instance(RetentionHoldFacts::class, $holds);
        $registry = \Mockery::mock(DataLifecycleRegistry::class);
        $registry->shouldReceive('forEachContext')->andReturnUsing(function (callable $operation): void {
            $tenant = app(TenantContext::class);
            $tenant->runFor(TenantKey::platform(), $operation);
            foreach ($this->schools as $school) {
                $tenant->runFor(new TenantKey('school', $school), $operation);
            }
        });
        app()->instance(DataLifecycleRegistry::class, $registry);
    }

    /** Only the disposable test base path changes. Production catalogs and capabilities remain untouched. */
    public static function localCatalog(): string
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (self::LOCAL_CAPABILITIES as $capability) {
            if (($catalog['capabilities'][$capability]['available'] ?? null) !== false) {
                throw new \LogicException('Reassess the component fixture after production capability changes: '.$capability);
            }
            $catalog['capabilities'][$capability] = ['available' => true, 'owner' => 'ai', 'reason' => 'Named AI component mechanics only; no external authority or scheduler.'];
        }
        $temporary = TestResourceGuard::storageRoot().'/native-privacy-catalog';
        if (! is_dir($temporary.'/bootstrap/catalog')) {
            mkdir($temporary.'/bootstrap/catalog', 0700, true);
        }
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            file_put_contents($temporary.'/bootstrap/catalog/'.$file, json_encode(ServiceCatalog::read($file), JSON_THROW_ON_ERROR));
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));

        return $temporary;
    }
}
