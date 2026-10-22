<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Contracts\ParentRelationshipReader;
use Illuminate\Support\Str;

/**
 * Owner handler for identity.guardianship.read: parent→student links as {parent_id, student_id} pairs.
 * parent only → all children; students only → their parents; both → links of that parent among the students.
 * Ids only, no profile fields.
 */
final readonly class GuardianshipHandlers
{
    public const int MAX_STUDENTS = 200;

    public function __construct(private ParentRelationshipReader $links) {}

    public function read(OperationRequest $request): HandlerResult
    {
        // Platform facts only: a foreign or school envelope is refused before any read.
        if (($request->scope['owner'] ?? null) !== 'identity' || ($request->scope['type'] ?? null) !== 'platform' || ($request->scope['id'] ?? null) !== null) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'identity.platform_scope_required']]);
        }
        $parentId = self::parentId($request);
        $studentIds = self::studentIds($request);
        if ($parentId === null && $studentIds === []) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload', 'reason' => 'identity.parent_or_students_required']]);
        }

        $links = [];
        if ($parentId !== null) {
            $children = $studentIds === [] ? $this->links->studentIdsForParent($parentId) : $this->links->childrenAmong($parentId, $studentIds);
            foreach ($children as $studentId) {
                $links[] = ['parent_id' => $parentId, 'student_id' => (string) $studentId];
            }
        } else {
            foreach ($this->links->parentsForStudents($studentIds) as $studentId => $parentIds) {
                foreach ($parentIds as $id) {
                    $links[] = ['parent_id' => (string) $id, 'student_id' => (string) $studentId];
                }
            }
        }
        $links = array_values(array_unique($links, SORT_REGULAR));
        usort($links, static fn (array $a, array $b): int => [$a['parent_id'], $a['student_id']] <=> [$b['parent_id'], $b['student_id']]);

        return new HandlerResult(['result' => ['links' => $links]]);
    }

    private static function parentId(OperationRequest $request): ?string
    {
        $id = $request->payload['parent_id'] ?? null;
        if ($id === null) {
            return null;
        }
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/parent_id', 'reason' => 'identity.uuid_required']]);
        }

        return $id;
    }

    /** @return list<string> */
    private static function studentIds(OperationRequest $request): array
    {
        $ids = $request->payload['student_ids'] ?? [];
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > self::MAX_STUDENTS) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/student_ids', 'reason' => 'identity.student_ids_0_200']]);
        }
        foreach ($ids as $i => $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/student_ids/'.$i, 'reason' => 'identity.uuid_required']]);
            }
        }

        return array_values(array_unique($ids));
    }
}
