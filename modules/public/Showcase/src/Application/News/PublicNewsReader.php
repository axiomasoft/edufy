<?php

declare(strict_types=1);

namespace Showcase\Application\News;

use LogicException;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;
use Showcase\Domain\Events\SocialDriverUnavailable;
use Social\Contracts\SocialPort;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;

final readonly class PublicNewsReader
{
    public function __construct(
        private SocialPort $social,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /** @return list<array{ref: string, body: ?string, status: string}> */
    public function forSchool(string $schoolId): array
    {
        return $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: fn (): array => $this->hydrateForSchool(schoolId: $schoolId),
        );
    }

    /** @return list<array{ref: string, body: ?string, status: string}> */
    private function hydrateForSchool(string $schoolId): array
    {
        $query = PostMeta::query();
        $table = $query->getModel()->getTable();

        $refs = ModelSnapshot::stringList($query
            ->where(column: "{$table}.school_id", operator: '=', value: $schoolId)
            ->where(column: "{$table}.kind", operator: '=', value: PostMetaKind::News->value)
            ->orderByDesc("{$table}.id")
            ->pluck("{$table}.sockit_post_ref")
            ->all());

        if ($refs === []) {
            return [];
        }

        try {
            return $this->social->hydrate(postRefs: $refs, viewerUserId: '00000000-0000-4000-8000-000000000000');
        } catch (LogicException) {
            $this->events->publish(new SocialDriverUnavailable(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: ['school_id' => $schoolId],
                actor: ['type' => 'system', 'id' => null],
            ));

            return [];
        }
    }
}
