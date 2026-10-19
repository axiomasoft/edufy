<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Application\Ports\Platform\ScopeLevelRegistry;
use ContentStudio\Contracts\KbContext;
use ContentStudio\Contracts\KbResolution;
use ContentStudio\Contracts\KbResolvedEntry;
use ContentStudio\Contracts\KbResolverPort;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

final readonly class KbResolver implements KbResolverPort
{
    public function __construct(
        private ScopeLevelRegistry|false|null $scopeLevels = null,
        private KbCandidateQuery|false|null $candidates = null,
    ) {}

    public function resolve(string $topicId, KbContext $context): KbResolution
    {
        OwnerAdmission::require('content.application.knowledge.kbresolver.resolve');
        $levels = OwnerAdmission::resolve($this->scopeLevels, ScopeLevelRegistry::class)->activeLevelsFor(resolver: 'kb');
        $carrierToLevel = $this->carrierIndex(levels: $levels);
        $platformKey = $this->platformKey(levels: $levels);
        $contextScopes = $this->contextScopes(levels: $levels, scopeIds: $context->scopeIds);
        $published = OwnerAdmission::resolve($this->candidates, KbCandidateQuery::class)->publishedForTopic(topicId: $topicId, studentAge: $context->studentAge, schoolId: app(KbReadAuthority::class)->schoolFor($levels, $context->scopeIds));
        $applicable = $published
            ->filter(fn (KbEntry $entry): bool => $this->matchesGeo(entry: $entry, contextScopes: $contextScopes))
            ->values();

        $overrideWinner = $this->selectOverride(
            entries: $applicable->where('mode', KbEntryMode::Override)->values(),
            carrierToLevel: $carrierToLevel,
            studentAge: $context->studentAge,
        );

        $additive = $this->orderAdditive(
            entries: $applicable->where('mode', KbEntryMode::Additive)->values(),
            carrierToLevel: $carrierToLevel,
            studentAge: $context->studentAge,
        );

        $ordered = [];
        $order = 1;
        if ($overrideWinner !== null) {
            $ordered[] = $this->toResolvedEntry(entry: $overrideWinner, carrierToLevel: $carrierToLevel, platformKey: $platformKey, studentAge: $context->studentAge, order: $order++);
        }

        foreach ($additive as $entry) {
            $ordered[] = $this->toResolvedEntry(entry: $entry, carrierToLevel: $carrierToLevel, platformKey: $platformKey, studentAge: $context->studentAge, order: $order++);
        }

        return new KbResolution(entries: $ordered);
    }

    /** @param  list<ScopeLevelDescriptor>  $levels
     * @return array<string, ScopeLevelDescriptor> */
    private function carrierIndex(array $levels): array
    {
        $index = [];
        foreach ($levels as $level) {
            if ($level->carrierTable !== null) {
                $index[$level->carrierTable] = $level;
            }
        }

        return $index;
    }

    /** @param  list<ScopeLevelDescriptor>  $levels */
    private function platformKey(array $levels): string
    {
        foreach ($levels as $level) {
            if ($level->carrierTable === null) {
                return $level->key;
            }
        }

        throw new LogicException('KB platform scope level is unavailable.');
    }

    /**
     * @param  list<ScopeLevelDescriptor>  $levels
     * @param  array<string, string|null>  $scopeIds
     * @return array<string, string>
     */
    private function contextScopes(array $levels, array $scopeIds): array
    {
        $scopes = [];
        foreach ($levels as $level) {
            $scopeId = $scopeIds[$level->key] ?? null;
            if ($level->carrierTable !== null && $scopeId !== null && $scopeId !== '') {
                $scopes[$level->carrierTable] = $scopeId;
            }
        }

        return $scopes;
    }

    /** @param  array<string, string>  $contextScopes */
    private function matchesGeo(KbEntry $entry, array $contextScopes): bool
    {
        if ($entry->scope_type === null) {
            return true;
        }

        return isset($contextScopes[$entry->scope_type])
            && $contextScopes[$entry->scope_type] === $entry->scope_id;
    }

    /**
     * @param  Collection<int, KbEntry>  $entries
     * @param  array<string, ScopeLevelDescriptor>  $carrierToLevel
     */
    private function selectOverride(Collection $entries, array $carrierToLevel, ?int $studentAge): ?KbEntry
    {
        $winner = null;
        $winnerGeo = null;
        $winnerAge = null;

        foreach ($entries as $entry) {
            $geo = $this->geoRank(entry: $entry, carrierToLevel: $carrierToLevel);
            $age = $this->ageRank(entry: $entry, studentAge: $studentAge);

            if ($winner === null || $geo < $winnerGeo || ($geo === $winnerGeo && $age < $winnerAge)) {
                $winner = $entry;
                $winnerGeo = $geo;
                $winnerAge = $age;
            }
        }

        return $winner;
    }

    /**
     * @param  Collection<int, KbEntry>  $entries
     * @param  array<string, ScopeLevelDescriptor>  $carrierToLevel
     * @return list<KbEntry>
     */
    private function orderAdditive(Collection $entries, array $carrierToLevel, ?int $studentAge): array
    {
        return array_values($entries
            ->sort(function (KbEntry $left, KbEntry $right) use ($carrierToLevel, $studentAge): int {
                $geoCompare = $this->geoRank(entry: $left, carrierToLevel: $carrierToLevel)
                    <=> $this->geoRank(entry: $right, carrierToLevel: $carrierToLevel);
                if ($geoCompare !== 0) {
                    return $geoCompare;
                }

                return $this->ageRank(entry: $left, studentAge: $studentAge)
                    <=> $this->ageRank(entry: $right, studentAge: $studentAge);
            })
            ->values()
            ->all());
    }

    /** @param  array<string, ScopeLevelDescriptor>  $carrierToLevel */
    private function geoRank(KbEntry $entry, array $carrierToLevel): int
    {
        if ($entry->scope_type === null) {
            return PHP_INT_MAX;
        }

        return $carrierToLevel[$entry->scope_type]->precedence ?? PHP_INT_MAX;
    }

    private function ageRank(KbEntry $entry, ?int $studentAge): int
    {
        if ($entry->age_min === null || $entry->age_max === null) {
            return PHP_INT_MAX;
        }

        if ($studentAge === null) {
            return (int) $entry->age_max - (int) $entry->age_min;
        }

        return (int) $entry->age_max - (int) $entry->age_min;
    }

    /** @param  array<string, ScopeLevelDescriptor>  $carrierToLevel */
    private function toResolvedEntry(KbEntry $entry, array $carrierToLevel, string $platformKey, ?int $studentAge, int $order): KbResolvedEntry
    {
        return new KbResolvedEntry(
            entryId: $entry->id,
            content: $entry->content,
            matchedScope: $this->matchedScope(entry: $entry, carrierToLevel: $carrierToLevel, platformKey: $platformKey),
            mode: $entry->mode->value,
            matchedByAge: $this->matchedByAge(entry: $entry, studentAge: $studentAge),
            applicationOrder: $order,
        );
    }

    /** @param  array<string, ScopeLevelDescriptor>  $carrierToLevel */
    private function matchedScope(KbEntry $entry, array $carrierToLevel, string $platformKey): string
    {
        if ($entry->scope_type === null) {
            return $platformKey;
        }

        return $carrierToLevel[$entry->scope_type]->key ?? $entry->scope_type;
    }

    private function matchedByAge(KbEntry $entry, ?int $studentAge): bool
    {
        if ($studentAge === null || $entry->age_min === null || $entry->age_max === null) {
            return false;
        }

        return $entry->age_min <= $studentAge && $entry->age_max >= $studentAge;
    }
}
