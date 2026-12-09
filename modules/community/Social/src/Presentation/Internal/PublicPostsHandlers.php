<?php

declare(strict_types=1);

namespace Social\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Social\Contracts\NewsFeed;
use Social\Contracts\SocialPort;
use Social\Domain\Models\PostMeta;

/** community.public_posts.read composes existing owner facts without changing publication or driver policy. */
final readonly class PublicPostsHandlers
{
    public function __construct(
        private TenantContext $tenant,
        private NewsFeed $news,
        private SocialPort $social,
    ) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $school = $request->payload['school_id'];
        if ($request->scope['owner'] !== 'community' || $request->scope['purpose'] !== 'public_posts.read'
            || $request->scope['type'] !== ($school === null ? 'platform' : 'school')
            || $request->scope['id'] !== $school) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'community.public_posts_scope_mismatch']]);
        }

        return $this->tenant->runFor($school === null ? TenantKey::platform() : new TenantKey('school', $school), function () use ($request, $school): HandlerResult {
            $refs = $request->payload['post_refs'];
            if ($refs === [] && $school !== null) {
                $refs = $this->news->newsPostRefs($school);
            }
            // PostMeta's global scope also admits platform rows for schools. This operation selects exactly
            // the requested school (or platform), before asking the live SocialPort about publication.
            $owned = PostMeta::query()->where('school_id', $school)->whereIn('sockit_post_ref', $refs)
                ->pluck('sockit_post_ref')->all();
            $refs = $this->social->publicPostRefs(array_values(array_intersect($refs, $owned)));
            $viewer = $request->payload['viewer_id'];

            return new HandlerResult(['result' => [
                'refs' => $refs,
                'posts' => $viewer === null || $refs === [] ? [] : $this->social->hydrate($refs, $viewer),
            ]]);
        });
    }
}
