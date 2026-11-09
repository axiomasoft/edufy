<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Identity;

use Closure;
use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/**
 * Parent links are identity-owned facts (identity.guardianship.read, ids only). Student batches of 200; an unanswered
 * or malformed read fails closed with CapabilityUnavailable naming the owner (no access is granted on doubt).
 */
final readonly class HttpParentRelationshipReader implements ParentRelationshipReader
{
    private const int BATCH = 200;

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function childrenAmong(string $parentId, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $children = [];
        foreach ($this->links($parentId, $studentIds) as [, $studentId]) {
            $children[$studentId] = true;
        }

        return array_keys($children);
    }

    public function parentsForStudents(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $parents = [];
        foreach ($this->links(null, $studentIds) as [$parentId, $studentId]) {
            $parents[$studentId][] = $parentId;
        }

        return $parents;
    }

    public function studentIdsForParent(string $parentId): array
    {
        return array_values(array_unique(array_map(static fn (array $link): string => $link[1], $this->links($parentId, []))));
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        return $this->links($parentId, [$studentId]) !== [];
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<array{0: string, 1: string}> [parent_id, student_id]
     */
    private function links(?string $parentId, array $studentIds): array
    {
        $links = [];
        foreach ($studentIds === [] ? [[]] : array_chunk(array_values(array_unique($studentIds)), self::BATCH) as $batch) {
            $result = $this->client->call('identity.guardianship.read', ['parent_id' => $parentId, 'student_ids' => $batch], ($this->context)('guardianship.read'));
            $rows = $result->data['result']['links'] ?? null;
            if (! $result->ok() || $result->pending() || ! is_array($rows)) {
                throw $this->unavailable(($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
            }
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_string($row['parent_id'] ?? null) || ! is_string($row['student_id'] ?? null)
                    || ($parentId !== null && $row['parent_id'] !== $parentId) || ($batch !== [] && ! in_array($row['student_id'], $batch, true))) {
                    throw $this->unavailable('contract_violation');
                }
                $links[] = [$row['parent_id'], $row['student_id']];
            }
        }

        return $links;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('school.identity.guardianship.read', 'identity', 'wire:'.$reason);
    }
}
