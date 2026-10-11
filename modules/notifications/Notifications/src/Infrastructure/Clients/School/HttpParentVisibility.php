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
 * C1.2: whether a parent may see a mark or behavior note is answered by the school (school.parent_visibility.*), in
 * the school scope of the delivery. Anything the owner does not confirm is not visible; an unanswered read fails
 * closed with CapabilityUnavailable naming the owner (a sensitive send never goes out on doubt).
 */
final readonly class HttpParentVisibility implements ParentVisibility
{
    /** @param Closure(string): CallContext $context school scope of the current tenant */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
    {
        return $this->read('marks', 'mark_ids', $markIds, $parentId, $at);
    }

    public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
    {
        return $this->read('behavior', 'note_ids', $noteIds, $parentId, $at);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, bool>
     */
    private function read(string $operation, string $key, array $ids, string $parentId, DateTimeImmutable $at): array
    {
        $visible = array_fill_keys($ids, false);
        if ($ids === []) {
            return $visible;
        }
        $result = $this->client->call('school.parent_visibility.'.$operation,
            [$key => array_values(array_unique($ids)), 'parent_id' => $parentId, 'at' => $at->format(DateTimeInterface::RFC3339)],
            ($this->context)('parent_visibility.'.$operation));
        $rows = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($rows)) {
            throw new CapabilityUnavailable('notifications.school.parent_visibility.'.$operation, 'school',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && array_key_exists($row['id'], $visible)) {
                $visible[$row['id']] = ($row['visible'] ?? false) === true;
            }
        }

        return $visible;
    }
}
