<?php

declare(strict_types=1);

namespace Journal\Presentation\Internal;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Journal\Contracts\ParentVisibility;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * C1.2: school.parent_visibility.* — the authoritative answer whether a parent may see a mark or behavior note at a
 * moment (link to the child, current mark version, open disputes, school delays). School scope only; an id of
 * another school is simply not visible.
 */
final readonly class ParentVisibilityWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private ParentVisibility $visibility) {}

    public function marks(OperationRequest $request): HandlerResult
    {
        return $this->answer($request, 'mark_ids', fn (array $ids, string $parent, DateTimeImmutable $at): array => $this->visibility->marks($ids, $parent, $at));
    }

    public function behavior(OperationRequest $request): HandlerResult
    {
        return $this->answer($request, 'note_ids', fn (array $ids, string $parent, DateTimeImmutable $at): array => $this->visibility->behavior($ids, $parent, $at));
    }

    /** @param callable(list<string>, string, DateTimeImmutable): array<string, bool> $read */
    private function answer(OperationRequest $request, string $key, callable $read): HandlerResult
    {
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $ids = array_values(array_unique(array_map(strval(...), (array) $request->payload[$key])));
        $parent = (string) $request->payload['parent_id'];
        $at = new DateTimeImmutable((string) $request->payload['at']);

        return $this->scope->run($request, function () use ($read, $ids, $parent, $at): HandlerResult {
            $visible = $ids === [] ? [] : $read($ids, $parent, $at);
            $result = [];
            foreach ($ids as $id) {
                $result[] = ['id' => $id, 'visible' => ($visible[$id] ?? false) === true];
            }

            return new HandlerResult(['result' => $result]);
        });
    }
}
