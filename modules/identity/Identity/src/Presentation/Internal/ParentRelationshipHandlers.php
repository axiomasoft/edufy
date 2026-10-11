<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Identity\Contracts\ParentRelationshipReader;

/**
 * C1.2: owner handlers for identity.parent_relationship_reader.* (bound for the first time; the contract existed since B2.1).
 * Read-only answers over identity parent links; ids only, no profile fields.
 */
final readonly class ParentRelationshipHandlers
{
    public function __construct(private ParentRelationshipReader $links) {}

    public function childrenAmong(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->links->childrenAmong(self::id($request, 'parent_id'), self::ids($request, 'student_ids'))]);
    }

    public function parentsForStudents(OperationRequest $request): HandlerResult
    {
        $result = [];
        foreach ($this->links->parentsForStudents(self::ids($request, 'student_ids')) as $studentId => $parentIds) {
            $result[] = ['student_id' => (string) $studentId, 'parent_ids' => array_values($parentIds)];
        }
        usort($result, static fn (array $a, array $b): int => strcmp($a['student_id'], $b['student_id']));

        return new HandlerResult(['result' => $result]);
    }

    public function studentIdsForParent(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->links->studentIdsForParent(self::id($request, 'parent_id'))]);
    }

    public function linksParentToStudent(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->links->linksParentToStudent(self::id($request, 'parent_id'), self::id($request, 'student_id'))]);
    }

    /** The request schema already guarantees a uuid string. */
    private static function id(OperationRequest $request, string $key): string
    {
        return (string) $request->payload[$key];
    }

    /** @return list<string> */
    private static function ids(OperationRequest $request, string $key): array
    {
        $ids = $request->payload[$key];

        return array_values(array_map(strval(...), is_array($ids) ? $ids : []));
    }
}
