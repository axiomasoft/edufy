<?php

declare(strict_types=1);

namespace Social\Application\Privacy;

use InvalidArgumentException;
use Social\Contracts\SocialSurface;

final readonly class FloorMatrix
{
    /** @var array<string, PolicyFloor> */
    private array $platformFloors;

    public function __construct()
    {
        $floors = config(key: 'social.floors', default: []);

        if (! is_array($floors)) {
            throw new InvalidArgumentException('Social floor matrix is not configured.');
        }

        $parsed = [];

        foreach ($floors as $surfaceKey => $floorConfig) {
            if (! is_string($surfaceKey) || ! is_array($floorConfig)) {
                throw new InvalidArgumentException('Social floor matrix entries must be keyed by surface name.');
            }

            $parsed[$surfaceKey] = PolicyFloor::fromConfig(
                surface: SocialSurface::from($surfaceKey),
                config: $this->stringKeyedConfig($floorConfig),
            );
        }

        $this->platformFloors = $parsed;
    }

    public function platformFloor(SocialSurface $surface): PolicyFloor
    {
        return $this->platformFloors[$surface->value]
            ?? throw new InvalidArgumentException("Platform floor for surface [{$surface->value}] is not configured.");
    }

    /**
     * @param  array<string, mixed>  $schoolFloorConfig
     */
    public function schoolFloor(SocialSurface $surface, array $schoolFloorConfig): PolicyFloor
    {
        $schoolFloor = PolicyFloor::fromConfig(surface: $surface, config: $schoolFloorConfig);
        $platformFloor = $this->platformFloor(surface: $surface);

        if (! $schoolFloor->isStricterThanOrEqualTo(platformMinimum: $platformFloor)) {
            throw new InvalidArgumentException('School floor cannot be softer than the platform minimum.');
        }

        return $schoolFloor;
    }

    /** @return array<string, PolicyFloor> */
    public function allPlatformFloors(): array
    {
        return $this->platformFloors;
    }

    /**
     * @param  array<mixed, mixed>  $config
     * @return array<string, mixed>
     */
    private function stringKeyedConfig(array $config): array
    {
        foreach ($config as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Social floor config keys must be strings.');
            }
        }

        return $config;
    }
}
