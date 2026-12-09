<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Panels;

use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\Group;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\GroupMember;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\OutboxEvent;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\Post;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\PostRevision;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\Receipt;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\SurfaceInstance;
use Social\Infrastructure\SocKit\Models\SocKit\EdufySocial\Tombstone;
use SocKit\Panels\Panel;
use SocKit\Panels\PanelProvider;

/** Consumer-owned panel. Register this class in config/sockit.php, panels. */
final class EdufySocialPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel->id('edufy.social')->hostTypes('school')
            ->connection('community')->schema('community')->prefix('soc_')
            ->modules('sockit.posts', 'sockit.groups');
        $models = [
            'group_members' => GroupMember::class,
            'groups' => Group::class,
            'outbox' => OutboxEvent::class,
            'post_revisions' => PostRevision::class,
            'posts' => Post::class,
            'receipts' => Receipt::class,
            'surface_instances' => SurfaceInstance::class,
            'tombstones' => Tombstone::class,
        ];
        // Keep consumer bindings when disabling a module; only active owners enter the runtime map.
        $owners = [
            'group_members' => 'sockit.groups',
            'groups' => 'sockit.groups',
            'outbox' => 'sockit.kernel',
            'post_revisions' => 'sockit.posts',
            'posts' => 'sockit.posts',
            'receipts' => 'sockit.kernel',
            'surface_instances' => 'sockit.kernel',
            'tombstones' => 'sockit.kernel',
        ];
        foreach ($owners as $entity => $owner) {
            if ($owner !== 'sockit.kernel' && ! in_array($owner, $panel->selectedModules(), true)) {
                unset($models[$entity]);
            }
        }

        return $panel->models($models);
    }
}
