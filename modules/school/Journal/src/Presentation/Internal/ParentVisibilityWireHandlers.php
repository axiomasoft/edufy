<?php

declare(strict_types=1);

namespace Journal\Presentation\Internal;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Journal\Contracts\ParentVisibility;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.parent_visibility.check — the authoritative answer whether a parent may see a mark or behavior note at a
 * moment (link to the child, current mark version, open disputes, school delays). School scope only; an id of
 * another school is simply not visible.
 */
final readonly class ParentVisibilityWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private ParentVisibility $visibility) {}

    /** school.parent_visibility.check: marks and behavior notes in one batch (1..200), answered in request order. */
    public function check(OperationRequest $request): HandlerResult
    {
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $items = $request->payload['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || $items === [] || count($items) > 200) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/items', 'reason' => 'school.parent_visibility_items_1_to_200']]);
        }
        $parent = $request->payload['parent_id'] ?? null;
        $at = $request->payload['at'] ?? null;
        if (! is_string($parent) || ! Str::isUuid($parent) || ! is_string($at) || strtotime($at) === false) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload', 'reason' => 'school.parent_visibility_parent_and_time']]);
        }
        $requested = [];
        foreach ($items as $item) {
            $kind = is_array($item) ? ($item['kind'] ?? null) : null;
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            if (! in_array($kind, ['mark', 'behavior'], true) || ! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/items', 'reason' => 'school.parent_visibility_item_invalid']]);
            }
            $requested[$kind.':'.$id] = ['kind' => $kind, 'id' => $id];
        }
        $moment = new DateTimeImmutable($at);

        return $this->scope->run($request, function () use ($requested, $parent, $moment): HandlerResult {
            $idsOf = static fn (string $kind): array => array_values(array_map(static fn (array $item): string => $item['id'], array_filter($requested, static fn (array $item): bool => $item['kind'] === $kind)));
            $markIds = $idsOf('mark');
            $behaviorIds = $idsOf('behavior');
            $visible = [
                'mark' => $markIds === [] ? [] : $this->visibility->marks($markIds, $parent, $moment),
                'behavior' => $behaviorIds === [] ? [] : $this->visibility->behavior($behaviorIds, $parent, $moment),
            ];

            return new HandlerResult(['result' => ['items' => array_values(array_map(
                static fn (array $item): array => $item + ['visible' => ($visible[$item['kind']][$item['id']] ?? false) === true],
                $requested,
            ))]]);
        });
    }
}
