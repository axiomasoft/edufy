<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\StateMachines;

use AiCore\Contracts\AvatarAdapterCatalog;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Exceptions\AvatarModeUnavailable;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class MediaModeMachine
{
    /** @return list<array{name: string, from: string, to: string}> */
    public static function topology(): array
    {
        return [
            ['name' => 'media.drop_to_avatar', 'from' => RealtimeMediaMode::Hybrid->value, 'to' => RealtimeMediaMode::AvatarStream->value],
            ['name' => 'media.raise_to_hybrid', 'from' => RealtimeMediaMode::AvatarStream->value, 'to' => RealtimeMediaMode::Hybrid->value],
            ['name' => 'media.drop_to_library', 'from' => RealtimeMediaMode::AvatarStream->value, 'to' => RealtimeMediaMode::LibraryAssist->value],
            ['name' => 'media.raise_to_avatar', 'from' => RealtimeMediaMode::LibraryAssist->value, 'to' => RealtimeMediaMode::AvatarStream->value],
            ['name' => 'media.drop_to_audio', 'from' => RealtimeMediaMode::LibraryAssist->value, 'to' => RealtimeMediaMode::AudioOnly->value],
            ['name' => 'media.raise_to_library', 'from' => RealtimeMediaMode::AudioOnly->value, 'to' => RealtimeMediaMode::LibraryAssist->value],
        ];
    }

    public static function degradeEdge(RealtimeMediaMode $from): ?string
    {
        return self::edge(from: $from, downward: true);
    }

    public static function upgradeEdge(RealtimeMediaMode $from): ?string
    {
        return self::edge(from: $from, downward: false);
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $allow = static fn (): bool => true;

        return array_map(function (array $edge) use ($allow): NamedTransition {
            $target = RealtimeMediaMode::from($edge['to']);

            return new NamedTransition(
                name: $edge['name'],
                from: [$edge['from']],
                to: $edge['to'],
                guard: function () use ($edge, $target): bool {
                    $raising = $target->rank() > RealtimeMediaMode::from($edge['from'])->rank();
                    if ($raising && $target->needsAvatarAdapter() && ! app(AvatarAdapterCatalog::class)->available()) {
                        throw AvatarModeUnavailable::missingAdapter(mode: $target->value);
                    }

                    return true;
                },
                policy: $allow,
                action: static fn (): null => null,
            );
        }, self::topology());
    }

    private static function edge(RealtimeMediaMode $from, bool $downward): ?string
    {
        foreach (self::topology() as $edge) {
            if ($edge['from'] !== $from->value) {
                continue;
            }

            $target = RealtimeMediaMode::from($edge['to']);
            $drops = $target->rank() < $from->rank();
            if ($drops === $downward) {
                return $edge['name'];
            }
        }

        return null;
    }
}
