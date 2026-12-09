<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Social\Application\Ports\Platform\ErasurePortResult;
use Social\Contracts\PostPublicationStatus;
use Social\Contracts\PrivacyDescriptor;
use Social\Contracts\SocialGroupRef;
use Social\Contracts\SocialPort;
use Social\Contracts\SocialPostRef;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;
use Social\Domain\Models\PostPromotion;
use Social\Infrastructure\Composition\OwnerAdmission;
use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\GroupRef;
use SocKit\Groups\Data\MembershipCommand;
use SocKit\Groups\Groups;
use SocKit\Operations\Data\CommandEnvelope;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Operations\OperationHandles;
use SocKit\Panels\Data\PanelId;
use SocKit\Posts\Data\PostCommand;
use SocKit\Posts\Data\PostTransition;
use SocKit\Posts\Posts;
use SocKit\Support\Data\ActorRef;
use SocKit\Support\Data\CommandKey;
use SocKit\Support\Data\CommandNamespace;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Support\Data\PayloadDigest;
use SocKit\Support\Data\ResourceRef;
use SocKit\Support\Data\Revision;
use SocKit\Support\Enums\ResourceKind;
use SocKit\Surfaces\Data\Incarnation;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class SocKitSocialDriver implements SocialPort
{
    public function __construct(private OperationHandles $handles, private Posts $posts, private Groups $groups,
        private TenantResolver $tenant, private EdufySocKitContourResolver $contours) {}

    public function publish(string $authorUserId, SocialSurface $surface, PrivacyDescriptor $privacy, ?string $body = null,
        PostPublicationStatus $status = PostPublicationStatus::Published): SocialPostRef
    {
        SocKitWireBoundary::outsideTransaction();
        $school = $this->tenant->current()->id;
        $kind = array_search($surface->value, EdufySurfaceKindMap::TO_PRIVACY_FLOOR, true);
        $row = DB::connection('community')->table('soc_surface_instances')->where([
            'panel' => 'edufy.social', 'kind' => $kind, 'installation' => $school, 'host_type' => 'school',
            'host_key' => $school, 'lifecycle' => 'live',
        ])->firstOrFail();
        $handle = $this->handles->forSurface(new SurfaceRef(new PanelId('edufy.social'), new SurfaceKindId($row->kind),
            new HostEntityRef('school', $school), new Incarnation((int) $row->incarnation)));
        $this->assertActor($handle, $authorUserId);
        $audience = match ($privacy->scope) {
            SocialScope::Direct => AudienceSpec::direct($handle->actor->actor),
            SocialScope::Group => AudienceSpec::group(new GroupRef($privacy->groupId ?? throw new LogicException('Group required'))),
            SocialScope::Contour => match ($privacy->contourLevel) {
                'class' => AudienceSpec::contour('class', new HostEntityRef('class', $this->contours->classFor($handle->surface) ?? throw new LogicException('Class binding required'))),
                'school' => AudienceSpec::contour('school', $handle->surface->host),
                default => throw new LogicException('Contour level required'),
            },
            SocialScope::Platform => AudienceSpec::platform(),
            SocialScope::Public => AudienceSpec::public(),
        };
        if ($status === PostPublicationStatus::Hidden) {
            throw new LogicException('Hidden posts require a moderation transition.');
        }
        $post = new PostCommand($handle->surface, $body ?? '', $audience, publish: $status === PostPublicationStatus::Published);
        $result = $this->posts->create($handle, $post, $this->command($handle, 'posts.create', $this->posts->digest($handle, $post)));
        if (! $result->operation->isSuccess() || $result->operation->resource === null
            || ($status === PostPublicationStatus::Published && ! $result->isPublished())) {
            throw new LogicException('SocKit publication was not confirmed.');
        }

        return new SocialPostRef($result->operation->resource->id);
    }

    public function hydrate(array $postRefs, string $viewerUserId): array
    {
        if ($postRefs === []) {
            return [];
        }
        $bySurface = [];
        foreach ($this->owned('soc_posts')->whereIn('id', $this->ids($postRefs))->get(['id', 'surface_kind', 'surface_incarnation']) as $row) {
            $bySurface[$row->surface_kind][$row->surface_incarnation][] = $row->id;
        }
        $visible = [];
        foreach ($bySurface as $kind => $incarnations) {
            foreach ($incarnations as $incarnation => $ids) {
                $handle = $this->handle($kind, $incarnation);
                $this->assertActor($handle, $viewerUserId);
                foreach (array_chunk($ids, 200) as $batch) {
                    $refs = array_map(fn (string $id) => new ResourceRef($handle->surface->panel, ResourceKind::Post, $id), $batch);
                    $views = $this->posts->readMany($handle, $refs);
                    foreach ($refs as $ref) {
                        $view = $views["{$ref->panel->value}:{$ref->kind->value}:{$ref->id}"] ?? null;
                        if ($view !== null) {
                            $visible[$ref->id] = ['ref' => $ref->id, 'body' => $view->body, 'status' => $view->publication->value];
                        }
                    }
                }
            }
        }

        return array_values(array_map(static fn ($id) => $visible[$id], array_intersect($postRefs, array_keys($visible))));
    }

    public function publicPostRefs(array $postRefs): array
    {
        if ($postRefs === [] || app(TenantContext::class)->isPlatform()) {
            return [];
        }
        $school = $this->tenant->current()->id;
        $promoted = PostPromotion::query()->where('school_id', $school)->whereNotNull('confirmed_at')->whereNotNull('confirmed_by')
            ->whereNotNull('author_user_id')->whereIn('sockit_post_ref', $postRefs)->pluck('sockit_post_ref')->all();
        $public = $this->owned('soc_posts')->whereIn('id', $this->ids($promoted))->where([
            'surface_kind' => 'edufy.school-public', 'publication_state' => 'published', 'visibility' => 'visible', 'content_state' => 'retained',
        ])->where('audience->scope', 'public')->whereExists(function (Builder $q): void {
            $q->from('soc_surface_instances as s')->whereColumn('s.panel', 'soc_posts.panel')->whereColumn('s.installation', 'soc_posts.installation')
                ->whereColumn('s.kind', 'soc_posts.surface_kind')->whereColumn('s.host_type', 'soc_posts.host_type')
                ->whereColumn('s.host_key', 'soc_posts.host_key')->whereColumn('s.incarnation', 'soc_posts.surface_incarnation')->where('s.lifecycle', 'live');
        })->pluck('id')->all();

        return array_values(array_intersect($postRefs, $public));
    }

    public function joinGroup(SocialGroupRef $groupRef, string $userId): void
    {
        $this->membership($groupRef, $userId, 'join');
    }

    public function leaveGroup(SocialGroupRef $groupRef, string $userId): void
    {
        $this->membership($groupRef, $userId, 'leave');
    }

    private function membership(SocialGroupRef $group, string $user, string $action): void
    {
        $row = $this->owned('soc_groups')->where('id', $group->ref)->firstOrFail();
        $handle = $this->handle($row->surface_kind, $row->surface_incarnation);
        $this->assertActor($handle, $user);
        $membership = new MembershipCommand(new ResourceRef($handle->surface->panel, ResourceKind::Group, $group->ref), $action);
        $revision = new Revision((int) $row->revision);
        $command = $this->command($handle, 'groups.'.$action, $this->groups->digest($handle, $membership, $revision), $revision);
        $result = $action === 'join' ? $this->groups->join($handle, $membership, $command) : $this->groups->leave($handle, $membership, $command);
        if (! $result->isSuccess()) {
            throw new LogicException('SocKit group membership change was not confirmed.');
        }
    }

    public function hide(SocialPostRef $postRef): void
    {
        $this->transition($postRef, 'hide');
    }

    public function restore(SocialPostRef $postRef): void
    {
        $this->transition($postRef, 'restore');
    }

    public function hideAtRevision(SocialPostRef $postRef, int $revision): void
    {
        $this->transition($postRef, 'hide', $revision);
    }

    private function transition(SocialPostRef $postRef, string $action, ?int $expected = null): void
    {
        $row = $this->owned('soc_posts')->where('id', $postRef->ref)->firstOrFail();
        $handle = $this->handle($row->surface_kind, $row->surface_incarnation);
        $revision = new Revision($expected ?? (int) $row->revision);
        $transition = new PostTransition($handle->surface, new ResourceRef($handle->surface->panel, ResourceKind::Post, $postRef->ref), $action, 'community.moderation');
        $command = $this->command($handle, 'posts.'.$action, $this->posts->transitionDigest($handle, $transition, $revision), $revision);
        if (! $this->posts->transition($handle, $transition, $command)->operation->isSuccess()) {
            throw new LogicException('SocKit moderation transition was not confirmed.');
        }
    }

    public function erase(string $subjectUserId): ErasurePortResult
    {
        OwnerAdmission::require('community.infrastructure.drivers.socialdrivermanager.erase');
        if (! Str::isUuid($subjectUserId)) {
            throw new LogicException('Subject erasure requires an account UUID.');
        }
        $db = DB::connection('community');
        $count = $db->transaction(function () use ($db, $subjectUserId): int {
            $posts = $db->table('soc_posts')->where('panel', 'edufy.social')->where('host_type', 'school')->whereColumn('host_key', 'installation');
            $current = app(TenantContextResolver::class)->currentOrNull();
            if ($current !== null && ! $current->isPlatform()) {
                $posts->where('installation', $current->storedId());
            }
            $posts = $posts->where('author_ref', (new ActorRef('account', $subjectUserId))->toWire())
                ->where('content_state', 'retained')->orderBy('id')->lockForUpdate()->pluck('id');
            foreach ($posts->chunk(200) as $ids) {
                $db->table('soc_post_revisions')->whereIn('post_id', $ids)->update(['body' => null, 'media_refs' => '[]', 'reason' => null]);
                $db->table('soc_posts')->whereIn('id', $ids)->update(['body' => null, 'media_refs' => '[]',
                    'visibility' => 'deleted', 'content_state' => 'erased', 'erased_at' => now(), 'updated_at' => now(),
                    'revision' => $db->raw('revision + 1'), 'privacy_revision' => $db->raw('revision + 1'), 'safety_generation' => $db->raw('revision + 1')]);
            }

            return $posts->count();
        });

        return new ErasurePortResult(true, true, ['posts' => $count]);
    }

    private function owned(string $table): Builder
    {
        $school = $this->tenant->current()->id;

        return DB::connection('community')->table($table)->where(['installation' => $school, 'panel' => 'edufy.social', 'host_type' => 'school', 'host_key' => $school]);
    }

    private function handle(string $kind, int $incarnation): OperationHandle
    {
        return $this->handles->forSurface(new SurfaceRef(new PanelId('edufy.social'), new SurfaceKindId($kind),
            new HostEntityRef('school', $this->tenant->current()->id), new Incarnation($incarnation)));
    }

    private function command(OperationHandle $handle, string $action, PayloadDigest $digest, ?Revision $revision = null): CommandEnvelope
    {
        return new CommandEnvelope(new CommandKey((string) Str::uuid7()),
            new CommandNamespace($handle->actor->installation, $handle->surface->panel, 'edufy.social', $action), $digest, $revision);
    }

    private function assertActor(OperationHandle $handle, string $id): void
    {
        if ($handle->actor->actor?->type !== 'account' || $handle->actor->actor->id !== $id) {
            throw new LogicException('Social actor differs from authenticated principal.');
        }
    }

    private function ids(array $refs): array
    {
        return array_values(array_filter($refs, static fn ($ref) => is_string($ref) && Str::isUuid($ref)));
    }
}
