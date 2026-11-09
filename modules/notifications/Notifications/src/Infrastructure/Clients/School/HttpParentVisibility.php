<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\School;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\School\ParentVisibility;

/**
 * Whether a parent may see a mark or behavior note is answered by the school (school.parent_visibility.check), in
 * the school scope of the delivery. Anything the owner does not confirm is not visible; an unanswered read fails
 * closed with CapabilityUnavailable naming the owner (a sensitive send never goes out on doubt).
 */
final readonly class HttpParentVisibility implements ParentVisibility
{
    /** @param Closure(string): CallContext $context school scope of the current tenant */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
    {
        return $this->read('marks', 'mark', $markIds, $parentId, $at);
    }

    public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
    {
        return $this->read('behavior', 'behavior', $noteIds, $parentId, $at);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, bool>
     */
    private function read(string $operation, string $kind, array $ids, string $parentId, DateTimeImmutable $at): array
    {
        $visible = array_fill_keys($ids, false);
        if ($ids === []) {
            return $visible;
        }
        foreach (array_chunk(array_keys($visible), 200) as $batch) {
            $result = $this->client->call('school.parent_visibility.check', [
                'items' => array_map(static fn (string $id): array => ['kind' => $kind, 'id' => $id], $batch),
                'parent_id' => $parentId,
                'at' => $at->format(DateTimeInterface::RFC3339),
            ], ($this->context)('parent_visibility.check'));
            $rows = $result->ok() && ! $result->pending() && is_array($result->data) ? ($result->data['result']['items'] ?? null) : null;
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new CapabilityUnavailable('notifications.school.parent_visibility.'.$operation, 'school',
                    'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
            }
            $requested = array_fill_keys($batch, true);
            foreach ($rows as $row) {
                if (is_array($row) && ($row['kind'] ?? null) === $kind && is_string($row['id'] ?? null)
                    && isset($requested[$row['id']])) {
                    $visible[$row['id']] = ($row['visible'] ?? false) === true;
                }
            }
        }

        return $visible;
    }
}
