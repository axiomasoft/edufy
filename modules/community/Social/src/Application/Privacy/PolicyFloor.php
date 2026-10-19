<?php

declare(strict_types=1);

namespace Social\Application\Privacy;

use InvalidArgumentException;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;

final readonly class PolicyFloor
{
    /**
     * @param  list<string>  $allowedScopes
     * @param  list<string>  $contourLevels
     */
    public function __construct(
        public SocialSurface $surface,
        public array $allowedScopes,
        public SocialScope $defaultScope,
        public SocialScope $maxScope,
        public SocialScope $minorMaxScope,
        public SocialScope $minorDefaultScope,
        public array $contourLevels,
    ) {}

    /** @param  array<string, mixed>  $config */
    public static function fromConfig(SocialSurface $surface, array $config): self
    {
        return new self(
            surface: $surface,
            allowedScopes: self::stringList($config, 'allowed_scopes'),
            defaultScope: SocialScope::from(self::string($config, 'default_scope')),
            maxScope: SocialScope::from(self::string($config, 'max_scope')),
            minorMaxScope: SocialScope::from(self::string($config, 'minor_max_scope')),
            minorDefaultScope: SocialScope::from(self::string($config, 'minor_default_scope')),
            contourLevels: self::stringList($config, 'contour_levels'),
        );
    }

    public function isStricterThanOrEqualTo(self $platformMinimum): bool
    {
        if (! $this->allowedScopesAreSubset(platform: $platformMinimum)) {
            return false;
        }

        if ($this->defaultScope->rank() > $platformMinimum->defaultScope->rank()) {
            return false;
        }

        if ($this->maxScope->rank() > $platformMinimum->maxScope->rank()) {
            return false;
        }

        if ($this->minorMaxScope->rank() > $platformMinimum->minorMaxScope->rank()) {
            return false;
        }

        if ($this->minorDefaultScope->rank() > $platformMinimum->minorDefaultScope->rank()) {
            return false;
        }

        return $this->contourLevelsAreSubset(platform: $platformMinimum);
    }

    /** @param  array<string, mixed>  $config */
    private static function string(array $config, string $key): string
    {
        $value = $config[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Floor config [{$key}] is required.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function stringList(array $config, string $key): array
    {
        $value = $config[$key] ?? null;

        if (! is_array($value)) {
            throw new InvalidArgumentException("Floor config [{$key}] must be an array.");
        }

        return array_values(array_map(
            static fn (mixed $item): string => is_string($item) ? $item : throw new InvalidArgumentException("Floor config [{$key}] must contain strings."),
            $value,
        ));
    }

    private function allowedScopesAreSubset(self $platform): bool
    {
        return array_diff($this->allowedScopes, $platform->allowedScopes) === [];
    }

    private function contourLevelsAreSubset(self $platform): bool
    {
        return array_diff($this->contourLevels, $platform->contourLevels) === [];
    }
}
