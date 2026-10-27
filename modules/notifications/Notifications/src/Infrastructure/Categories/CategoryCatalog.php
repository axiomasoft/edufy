<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Categories;

use Edufy\Wire\Contracts\ContractCatalog;
use LogicException;
use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\NotificationChannel;
use stdClass;

/** Immutable producer data only: no foreign classes or Platform module discovery. */
final readonly class CategoryCatalog
{
    public function __construct(private ContractCatalog $contracts) {}

    /** @return array<string, array{producer: string, module_short: string, additional_intent_producers: list<string>, definition: CategoryDefinition}> */
    public function entries(): array
    {
        $files = glob($this->contracts->contractsDir.'/*/notifications/v1/categories.json') ?: [];
        if ($files === []) {
            throw new LogicException('Notifications category catalogs are missing from the release.');
        }
        sort($files, SORT_STRING);
        $entries = [];
        $modules = [];
        $producers = [];
        foreach ($files as $file) {
            $document = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);
            if (! $document instanceof stdClass || count(get_object_vars($document)) !== 2
                || ! is_string($document->producer ?? null) || preg_match('/^[a-z][a-z0-9_-]*$/D', $document->producer) !== 1
                || $document->producer !== basename(dirname($file, 3)) || ! is_array($document->categories ?? null)) {
                throw new LogicException('Invalid Notifications category catalog: '.$file);
            }
            $producers[$document->producer] = true;
            foreach ($document->categories as $entry) {
                $definition = $this->definition($entry);
                $additional = property_exists($entry, 'additional_intent_producers') ? $entry->additional_intent_producers : [];
                if (! is_array($additional)) {
                    throw new LogicException('Additional intent producers must be a list of explicit services.');
                }
                $seen = [];
                foreach ($additional as $producer) {
                    if (! is_string($producer) || preg_match('/^[a-z][a-z0-9_-]*$/D', $producer) !== 1
                        || $producer === $document->producer || isset($seen[$producer])) {
                        throw new LogicException('Invalid or duplicate additional intent producer.');
                    }
                    $seen[$producer] = true;
                }
                if (isset($entries[$definition->key->value])) {
                    throw new LogicException('Duplicate notification category: '.$definition->key->value);
                }
                if (isset($modules[$entry->module_short]) && $modules[$entry->module_short] !== $document->producer) {
                    throw new LogicException('Notification producer module is declared by multiple services.');
                }
                $modules[$entry->module_short] = $document->producer;
                $entries[$definition->key->value] = ['producer' => $document->producer, 'module_short' => $entry->module_short,
                    'additional_intent_producers' => $additional, 'definition' => $definition];
            }
        }
        foreach ($entries as $entry) {
            foreach ($entry['additional_intent_producers'] as $producer) {
                if (! isset($producers[$producer])) {
                    throw new LogicException('Additional intent producer has no release catalog: '.$producer);
                }
            }
        }
        $manual = $entries['moderation_crisis'] ?? null;
        if ($manual === null || $manual['producer'] !== 'moderation' || $manual['module_short'] !== 'moderation'
            || ! $manual['definition']->isCrisisFloor) {
            throw new LogicException('The mandatory moderation_crisis category must belong to moderation.');
        }
        ksort($entries);

        return $entries;
    }

    private function definition(mixed $entry): CategoryDefinition
    {
        if (! $entry instanceof stdClass || count(get_object_vars($entry)) !== 7 + (int) property_exists($entry, 'additional_intent_producers')
            || ! is_string($entry->key ?? null) || preg_match('/^[a-z][a-z0-9_]{0,29}$/D', $entry->key) !== 1 || ! is_string($entry->module_short ?? null)
            || preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $entry->module_short) !== 1
            || ! is_string($entry->description ?? null) || $entry->description === ''
            || ! is_bool($entry->is_crisis_floor ?? null) || ! is_bool($entry->default_enabled ?? null) || ! is_bool($entry->is_active ?? null)
            || ! is_array($entry->allowed_channels ?? null)) {
            throw new LogicException('Invalid notification category declaration.');
        }
        $channels = [];
        foreach ($entry->allowed_channels as $channel) {
            if (! is_string($channel) || NotificationChannel::tryFrom($channel) === null || isset($channels[$channel])) {
                throw new LogicException('Invalid or duplicate notification category channel.');
            }
            $channels[$channel] = NotificationChannel::from($channel);
        }

        return new CategoryDefinition(
            key: new CategoryKey($entry->key), allowedChannels: array_values($channels), description: $entry->description,
            isCrisisFloor: $entry->is_crisis_floor, defaultEnabled: $entry->default_enabled, isActive: $entry->is_active,
        );
    }
}
