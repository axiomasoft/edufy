<?php

declare(strict_types=1);

namespace Notifications\Application\Categories;

use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Infrastructure\Categories\CategoryCatalog;

final readonly class SynchronizeCategoryCatalog
{
    public function __construct(private CategoryCatalog $catalog) {}

    /** Returns the number of inserted or changed rows; an unchanged release performs no writes. */
    public function synchronize(): int
    {
        // Validate every file before opening a transaction or modifying the projection.
        $entries = $this->catalog->entries();

        return DB::transaction(function () use ($entries): int {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['notifications-category-catalog']);
            $existing = NotificationCategoryRecord::query()->lockForUpdate()->get()->keyBy('key');
            foreach ($existing as $key => $row) {
                $entry = $entries[$key] ?? null;
                if ($entry !== null && $row->owner_module !== $entry['module_short']) {
                    throw new LogicException('Category catalog cannot change its owner: '.$key);
                }
                if ($row->is_crisis_floor && ($entry === null || ! $entry['definition']->isCrisisFloor)) {
                    throw new LogicException('Category catalog cannot remove or weaken an established crisis floor: '.$key);
                }
            }
            $changed = 0;
            foreach ($entries as $key => $entry) {
                $definition = $entry['definition'];
                $row = $existing->get($key) ?? new NotificationCategoryRecord(['key' => $key]);
                $row->fill([
                    'owner_module' => $entry['module_short'], 'is_crisis_floor' => $definition->isCrisisFloor,
                    'default_enabled' => $definition->defaultEnabled, 'description' => $definition->description, 'is_active' => $definition->isActive,
                    'allowed_channels' => array_map(static fn (NotificationChannel $channel): string => $channel->value, $definition->allowedChannels),
                ]);
                if (! $row->exists || $row->isDirty()) {
                    $row->save();
                    $changed++;
                }
            }
            foreach ($existing as $key => $row) {
                if (! isset($entries[$key]) && $row->is_active) {
                    $row->is_active = false;
                    $row->save();
                    $changed++;
                }
            }

            return $changed;
        });
    }
}
