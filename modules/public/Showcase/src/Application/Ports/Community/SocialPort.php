<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Read-only public post facts owned by community. */
interface SocialPort
{
    /**
     * @param  list<string>  $postRefs
     * @return list<array{ref: string, body: ?string, status: string}>
     */
    public function hydrate(array $postRefs, string $viewerUserId): array;

    /** @param list<string> $postRefs
     * @return list<string> Published posts whose effective package visibility is public.
     */
    public function publicPostRefs(array $postRefs): array;
}
