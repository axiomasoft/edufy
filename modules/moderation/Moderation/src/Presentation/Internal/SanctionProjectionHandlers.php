<?php

declare(strict_types=1);

namespace Moderation\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Domain\Models\SanctionChange;

/** Fixed historical enumeration and bounded catch-up; never activates consumer completeness. */
final readonly class SanctionProjectionHandlers
{
    public function __construct(private ModerationQueryScope $scope) {}

    public function snapshot(OperationRequest $request): HandlerResult
    {
        return $this->withinScope($request, function () use ($request): HandlerResult {
            $token = $request->payload['continuation'] ?? null;
            if ($token === null) {
                $source = $this->source();
                $id = (string) Str::uuid();
                DB::table('mod_sanction_snapshots')->insert([
                    'id' => $id, 'source_epoch' => $source->epoch, 'caller' => $request->caller->service,
                    'scope_type' => $request->scope['type'], 'scope_id' => $request->scope['id'],
                    'watermark' => $source->watermark, 'expires_at' => now('UTC')->addDay(),
                ]);
                $cursor = ['generation' => $id, 'mode' => 'snapshot', 'after' => null];
            } else {
                $cursor = $this->decode($token, 'snapshot');
            }
            $generation = $this->generation($request, $cursor['generation']);
            $size = $request->payload['page_size'] ?? 100;
            $query = $this->history($request)->where('position', '<=', $generation->watermark);
            if ($cursor['after'] !== null) {
                $query->where('sanction_id', '>', $cursor['after']);
            }
            $rows = $query->selectRaw('DISTINCT ON (sanction_id) *')
                ->orderBy('sanction_id')->orderByDesc('position')->limit($size + 1)->get();
            $more = $rows->count() > $size;
            $rows = $rows->take($size);

            return new HandlerResult($this->metadata($generation) + [
                'watermark' => (string) $generation->watermark,
                'records' => $rows->map(fn (SanctionChange $row): array => $this->facts($row))->values()->all(),
                'complete' => ! $more,
                'continuation' => $more ? $this->encode(['generation' => $generation->id, 'mode' => 'snapshot', 'after' => $rows->last()->sanction_id]) : null,
                'replay_cursor' => $this->encode(['generation' => $generation->id, 'mode' => 'changes', 'after' => (string) $generation->watermark, 'through' => null]),
            ]);
        });
    }

    public function changes(OperationRequest $request): HandlerResult
    {
        return $this->withinScope($request, function () use ($request): HandlerResult {
            $cursor = $this->decode($request->payload['cursor'], 'changes');
            $generation = $this->generation($request, $cursor['generation']);
            $through = $cursor['through'] ?? (string) $this->source()->watermark;
            $size = $request->payload['page_size'] ?? 100;
            $rows = $this->history($request)->where('position', '>', $cursor['after'])
                ->where('position', '<=', $through)->orderBy('position')->limit($size + 1)->get();
            $more = $rows->count() > $size;
            $rows = $rows->take($size);
            // Positions belonging to other scopes are deliberately skipped, including an empty page.
            $after = $more ? (string) $rows->last()->position : $through;

            return new HandlerResult($this->metadata($generation) + [
                'watermark' => (string) $through,
                'changes' => $rows->map(fn (SanctionChange $row): array => [
                    'position' => (string) $row->position, 'record' => $this->facts($row),
                ])->values()->all(),
                'complete' => ! $more,
                'cursor' => $this->encode(['generation' => $generation->id, 'mode' => 'changes', 'after' => $after, 'through' => $more ? $through : null]),
            ]);
        });
    }

    private function withinScope(OperationRequest $request, callable $operation): HandlerResult
    {
        $platform = str_contains($request->operation->id, '.platform_');
        if ($request->scope['type'] !== ($platform ? 'platform' : 'school')) {
            throw new WireException(ErrorCode::Forbidden, [['reason' => 'moderation.export_scope_not_granted']]);
        }

        return $this->scope->run($request, $operation);
    }

    private function source(): object
    {
        // READ COMMITTED sees only the committed counter and its already committed history.
        return DB::table('mod_sanction_source')->where('id', 1)->firstOrFail();
    }

    private function generation(OperationRequest $request, string $id): object
    {
        $generation = DB::table('mod_sanction_snapshots')->where('id', $id)->first();
        if ($generation === null) {
            throw new WireException(ErrorCode::Conflict, [['reason' => 'moderation.snapshot_restart_required']]);
        }
        if ($generation->caller !== $request->caller->service
            || $generation->scope_type !== $request->scope['type'] || $generation->scope_id !== $request->scope['id']) {
            throw new WireException(ErrorCode::Forbidden, [['reason' => 'moderation.snapshot_scope_or_caller_mismatch']]);
        }
        if (now('UTC')->gte($generation->expires_at) || $generation->source_epoch !== $this->source()->epoch) {
            throw new WireException(ErrorCode::Conflict, [['reason' => 'moderation.snapshot_restart_required']]);
        }

        return $generation;
    }

    private function history(OperationRequest $request): Builder
    {
        $query = SanctionChange::query();

        return $request->scope['id'] === null
            ? $query->whereNull('mod_sanction_changes.school_id')
            : $query->where('mod_sanction_changes.school_id', $request->scope['id']);
    }

    private function facts(SanctionChange $row): array
    {
        return [
            'sanction_id' => $row->sanction_id, 'user_id' => $row->user_id, 'school_id' => $row->school_id,
            'scope' => $row->school_id === null ? 'platform' : 'school', 'kind' => $row->kind,
            'sanction_status' => $row->sanction_status, 'sanction_revision' => $row->sanction_revision,
            'deleted' => $row->deleted,
        ];
    }

    private function metadata(object $generation): array
    {
        return [
            'snapshot_id' => $generation->id, 'source_epoch' => $generation->source_epoch,
            'covered_scope' => ['type' => $generation->scope_type, 'id' => $generation->scope_id],
            'snapshot_watermark' => (string) $generation->watermark,
            'expires_at' => (new \DateTimeImmutable($generation->expires_at))->format(DATE_ATOM),
        ];
    }

    private function encode(array $cursor): string
    {
        return Crypt::encryptString(json_encode($cursor, JSON_THROW_ON_ERROR));
    }

    private function decode(string $token, string $mode): array
    {
        try {
            $cursor = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'moderation.invalid_projection_cursor']]);
        }
        if (! is_array($cursor) || ($cursor['mode'] ?? null) !== $mode || ! is_string($cursor['generation'] ?? null)
            || ! Str::isUuid($cursor['generation']) || ! array_key_exists('after', $cursor)) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'moderation.invalid_projection_cursor']]);
        }

        return $cursor;
    }
}
