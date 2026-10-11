<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Identity;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\Identity\ParentRelationshipReader;

/**
 * C1.2: parent links are identity-owned facts (identity.parent_relationship_reader.*). Ids only; an unanswered
 * or malformed read fails closed with CapabilityUnavailable naming the owner (no access is granted on doubt).
 */
final readonly class HttpParentRelationshipReader implements ParentRelationshipReader
{
    private const string PREFIX = 'identity.parent_relationship_reader.';

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function childrenAmong(string $parentId, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return $this->ids($this->read('children_among', ['parent_id' => $parentId, 'student_ids' => array_values(array_unique($studentIds))]), 'children_among');
    }

    public function parentsForStudents(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $rows = $this->read('parents_for_students', ['student_ids' => array_values(array_unique($studentIds))]);
        $parents = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row) || ! is_string($row['student_id'] ?? null) || ! is_array($row['parent_ids'] ?? null)) {
                throw $this->unavailable('parents_for_students', 'contract_violation');
            }
            $parents[$row['student_id']] = $this->ids($row['parent_ids'], 'parents_for_students');
        }

        return $parents;
    }

    public function studentIdsForParent(string $parentId): array
    {
        return $this->ids($this->read('student_ids_for_parent', ['parent_id' => $parentId]), 'student_ids_for_parent');
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        $linked = $this->read('links_parent_to_student', ['parent_id' => $parentId, 'student_id' => $studentId]);
        if (! is_bool($linked)) {
            throw $this->unavailable('links_parent_to_student', 'contract_violation');
        }

        return $linked;
    }

    /** @param array<string, mixed> $payload */
    private function read(string $operation, array $payload): mixed
    {
        $result = $this->client->call(self::PREFIX.$operation, $payload, ($this->context)('parent_relationship_reader.'.$operation));
        if (! $result->ok() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($operation, ($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $result->data['result'];
    }

    /** @return list<string> */
    private function ids(mixed $ids, string $operation): array
    {
        if (! is_array($ids) || array_filter($ids, static fn (mixed $id): bool => ! is_string($id)) !== []) {
            throw $this->unavailable($operation, 'contract_violation');
        }

        return array_values($ids);
    }

    private function unavailable(string $operation, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('notifications.identity.parent_relationship_reader.'.$operation, 'identity', 'wire:'.$reason);
    }
}
