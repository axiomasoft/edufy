<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit\Surfaces;

use LogicException;
use Social\Infrastructure\SocKit\EdufySurfaceKindMap;
use SocKit\Audience\Data\PrivacyFloor;
use SocKit\Audience\Enums\Scope;
use SocKit\Panels\Data\PanelId;
use SocKit\Surfaces\Data\SurfaceKindId;
use SocKit\Surfaces\Surface;
use SocKit\Surfaces\SurfaceProvider;

class EdufySocialSurfaceProvider extends SurfaceProvider
{
    protected const string KIND = 'edufy.tenant-default';

    public function surface(Surface $surface): Surface
    {
        $key = EdufySurfaceKindMap::privacyFloorKey(new SurfaceKindId(static::KIND));
        $row = config('social.floors.'.$key);
        if ($key === null || ! is_array($row)) {
            throw new LogicException('Missing Edufy surface policy.');
        }
        $surface->panel(new PanelId('edufy.social'))->kind(static::KIND)->host('school')->features('posts', 'groups')
            ->setting('edufy.privacy_floor', json_encode($row, JSON_THROW_ON_ERROR));

        // F3 requires an allowed minor default. On adult-only surfaces the host admission
        // and containment policies reject every minor before using the native envelope.
        $nativeScopes = array_unique([...$row['allowed_scopes'], $row['minor_default_scope']]);

        return $surface->floor(new PrivacyFloor(
            array_map(Scope::from(...), array_values($nativeScopes)), Scope::from($row['default_scope']),
            Scope::from($row['max_scope']), Scope::from($row['minor_default_scope']),
            Scope::from($row['minor_max_scope']), $row['contour_levels'],
        ));
    }
}
