<?php

declare(strict_types=1);

namespace Moderation\Application\Queue;

use Illuminate\Support\Str;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;

final readonly class RescreenHeldJob
{
    public function __construct(private PrescreenGate|false|null $prescreen = null, private ResolveHeldContent|false|null $resolve = null) {}

    public function handle(?string $heldId = null): int
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.queue.rescreenheldjob.handle');
        $query = HeldContent::query()->where('status', HeldContentStatus::Held)->whereNull('case_id');
        if ($heldId !== null) {
            $query->whereKey($heldId);
        }

        $processed = 0;
        foreach ($query->get() as $held) {
            $request = [
                'school_id' => $held->school_id,
                'surface' => $held->surface,
                'content_ref' => $held->content_ref,
                'body' => $held->original_body,
                'original_body' => $held->original_body,
                'age_band' => 'child',
                'request_id' => (string) Str::uuid7(),
                'minor_surface' => $held->minor_surface,
            ];
            $result = \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->prescreen, \Moderation\Contracts\PrescreenGate::class)->screen(request: $request);
            if (($result['unconfigured'] ?? false) === true) {
                continue;
            }
            if ($result['state'] === 'held') {
                $held->forceFill(['request_id' => $request['request_id'], 'case_id' => $result['case_id'] ?? null])->save();

                continue;
            }
            \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->resolve, \Moderation\Application\Queue\ResolveHeldContent::class)->execute(
                heldId: $held->id,
                resolution: ['verdict' => $result['state'] === 'published' ? 'allow' : 'reject', 'content_out' => $result['published_body'] ?? null, 'original_body' => $held->original_body, 'reasons' => $result['reasons'] ?? ['Rescreen rejected.']],
                actorId: null,
            );
            $processed++;
        }

        return $processed;
    }
}
