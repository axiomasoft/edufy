<?php

declare(strict_types=1);

namespace Showcase\Application\News;

use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use LogicException;
use Showcase\Application\Ports\Community\NewsFeed;
use Showcase\Application\Ports\Community\SocialPort;
use Showcase\Domain\Events\SocialDriverUnavailable;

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
        return $this->tenant->runFor(new TenantKey('school', $schoolId), fn (): array => $this->hydrateForSchool(schoolId: $schoolId));
    }

    /** @return list<array{ref: string, body: ?string, status: string}> */
    private function hydrateForSchool(string $schoolId): array
    {
        try {
            $refs = ModelSnapshot::stringList(app(NewsFeed::class)->newsPostRefs($schoolId));

            if ($refs === []) {
                return [];
            }

            return $this->social->hydrate(postRefs: $refs, viewerUserId: '00000000-0000-4000-8000-000000000000');
        } catch (LogicException|CapabilityUnavailable) {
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
