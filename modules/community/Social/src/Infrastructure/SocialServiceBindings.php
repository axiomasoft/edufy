<?php

declare(strict_types=1);

namespace Social\Infrastructure;

use Illuminate\Contracts\Foundation\Application;
use Social\Application\Groups\GroupMembershipGate;
use Social\Application\Groups\JoinGroup;
use Social\Application\Posts\PostMetaService;
use Social\Application\Posts\PromotePost;
use Social\Application\Posts\PublishPost;
use Social\Application\Privacy\FloorMatrix;
use Social\Application\Privacy\ScopeProjector;
use Social\Application\Resolvers\ActorResolver;
use Social\Application\Resolvers\ContourResolver;
use Social\Application\Resolvers\TenantResolver;
use Social\Application\SocialEvents;
use Social\Application\Surfaces\ArchiveClassSurface;
use Social\Contracts\SocialPort;
use Social\Infrastructure\Drivers\FakeSocialDriver;
use Social\Infrastructure\Drivers\SocialDriverManager;
use Social\Infrastructure\Persistence\ClassSurfaceStoreRepository;

final class SocialServiceBindings
{
    public static function register(Application $app): void
    {
        $app->singleton(FakeSocialDriver::class, FakeSocialDriver::class);
        $app->scoped(SocialPort::class, SocialDriverManager::class);
        $app->scoped(TenantResolver::class, TenantResolver::class);
        $app->scoped(ActorResolver::class, ActorResolver::class);
        $app->scoped(ContourResolver::class, ContourResolver::class);
        $app->scoped(FloorMatrix::class, FloorMatrix::class);
        $app->scoped(ScopeProjector::class, ScopeProjector::class);
        $app->scoped(PostMetaService::class, PostMetaService::class);
        $app->scoped(PublishPost::class, PublishPost::class);
        $app->scoped(PromotePost::class, PromotePost::class);
        $app->scoped(GroupMembershipGate::class, GroupMembershipGate::class);
        $app->scoped(JoinGroup::class, JoinGroup::class);
        $app->scoped(ArchiveClassSurface::class, ArchiveClassSurface::class);
        $app->scoped(ClassSurfaceStoreRepository::class, ClassSurfaceStoreRepository::class);
        $app->scoped(SocialEvents::class, SocialEvents::class);
    }
}
