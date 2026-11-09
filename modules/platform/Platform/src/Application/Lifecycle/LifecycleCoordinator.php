<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Platform\Contracts\AuditRetention;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Lifecycle\LifecycleOwners;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\LifecycleAcknowledgement;
use Platform\Domain\Models\LifecycleCommand;

/** Pins owners, stores one command each, and completes only on terminal acks of the current version. */
final readonly class LifecycleCoordinator
{
    public function __construct(private AuditPort $audit, private ?AuditRetention $retention = null) {}

    /** @param array<string, mixed> $scope */
    public function submit(string $subjectUserId, string $requestedBy, string $purpose, array $scope, ?string $schoolId): ErasureRequest
    {
        if (! in_array($purpose, ['erasure', 'retention'], true)) {
            throw new LogicException('Unknown lifecycle purpose.');
        }

        return DB::transaction(function () use ($subjectUserId, $requestedBy, $purpose, $scope, $schoolId): ErasureRequest {
            $open = ErasureRequest::query()->where('subject_user_id', $subjectUserId)->whereIn('status', ['received', 'in_progress', 'pending', 'blocked'])->lockForUpdate()->first();
            if ($open instanceof ErasureRequest) {
                if ($open->purpose !== $purpose) {
                    throw new WireException(ErrorCode::Conflict);
                }

                return $open;
            }
            /** @var ErasureRequest $request */
            $request = ErasureRequest::query()->create([
                'subject_user_id' => $subjectUserId,
                'requested_by' => $requestedBy,
                'requested_at' => now(),
                'sla_due_at' => now()->addDays(30),
                'school_id' => $schoolId,
                'purpose' => $purpose,
                'scope' => $scope,
                'required_owners' => LifecycleOwners::PINNED,
                'version' => 1,
            ]);
            $this->pinCommands(request: $request, version: 1);
            $this->audit->write(new AuditRecord(
                action: 'privacy.erasure.requested',
                actorId: $requestedBy,
                schoolId: $request->school_id,
                objectType: 'erasure_request',
                objectId: $request->id,
                payload: ['subject_user_id' => $subjectUserId, 'purpose' => $purpose, 'version' => 1, 'sla_due_at' => $request->sla_due_at->toIso8601String(), 'owners' => LifecycleOwners::PINNED],
            ));

            return $request;
        });
    }

    public function advance(string $requestId): ErasureRequest
    {
        return DB::transaction(function () use ($requestId): ErasureRequest {
            /** @var ErasureRequest $request */
            $request = ErasureRequest::query()->lockForUpdate()->findOrFail($requestId);
            if (in_array($request->status, [ErasureStatus::Completed, ErasureStatus::Rejected], true)) {
                throw new LogicException('A terminal lifecycle request cannot change version.');
            }
            $version = $request->version + 1;
            $request->forceFill(['version' => $version, 'status' => ErasureStatus::Pending, 'completed_at' => null])->save();
            $this->pinCommands(request: $request, version: $version);

            return $request->refresh();
        });
    }

    /**
     * @param  list<string>  $entryIds
     * @return array{command_id: string, version: int, disposition: string, state: string}
     */
    public function acknowledge(string $owner, string $commandId, int $version, string $disposition, ?string $deletedAt = null, array $entryIds = []): array
    {
        if (! in_array($owner, LifecycleOwners::commanded(), true) || ! in_array($disposition, LifecycleOwners::DISPOSITIONS, true)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return DB::transaction(function () use ($owner, $commandId, $version, $disposition, $deletedAt, $entryIds): array {
            /** @var LifecycleCommand|null $command */
            $command = LifecycleCommand::query()->whereKey($commandId)->lockForUpdate()->first();
            if ($command === null || $command->owner !== $owner || $command->version !== $version) {
                throw new WireException(ErrorCode::NotFound);
            }
            $existing = LifecycleAcknowledgement::query()->where('command_id', $command->id)->where('version', $version)->first();
            if ($existing instanceof LifecycleAcknowledgement) {
                if ($existing->disposition !== $disposition) {
                    throw new WireException(ErrorCode::IdempotencyConflict);
                }
                /** @var ErasureRequest $request */
                $request = ErasureRequest::query()->findOrFail($command->request_id);

                return $this->outcome(command: $command, request: $request, disposition: $existing->disposition);
            }
            $ack = new LifecycleAcknowledgement;
            $ack->forceFill([
                'request_id' => $command->request_id,
                'command_id' => $command->id,
                'owner' => $owner,
                'version' => $version,
                'disposition' => $disposition,
                'entry_ids' => $entryIds === [] ? null : array_values($entryIds),
                'deleted_at' => $deletedAt,
                'created_at' => now(),
            ])->save();
            $command->forceFill([
                'status' => $disposition,
                'disposition' => $disposition,
                'acknowledged_at' => now(),
                'checkpoint' => ['phase' => 'acknowledged', 'attempt' => $command->attempts, 'at' => now()->toIso8601String()],
            ])->save();
            /** @var ErasureRequest $request */
            $request = ErasureRequest::query()->lockForUpdate()->findOrFail($command->request_id);
            if ($owner === 'identity' && $disposition === 'deleted') {
                $this->storeSubjectEvidence(request: $request, command: $command, disposition: $disposition, deletedAt: $deletedAt ?? now()->toIso8601String());
            }
            if ($owner === 'school' && $version === $request->version) {
                $this->storeDirectory(command: $command, version: $version, entryIds: $entryIds);
            }
            if ($version === $request->version) {
                $this->finish(request: $request);
            }
            $request->refresh();

            return $this->outcome(command: $command->refresh(), request: $request, disposition: $disposition);
        });
    }

    /** @return array{request_id: string, state: string, pending_owners: list<string>, commands: list<array{owner: string, command_id: string, version: int, status: string}>} */
    public function status(string $requestId): array
    {
        /** @var ErasureRequest $request */
        $request = ErasureRequest::query()->findOrFail($requestId);

        return [
            'request_id' => $request->id,
            'state' => $request->status->value,
            'pending_owners' => $this->pendingOwners(request: $request),
            'commands' => $this->commandViews(request: $request),
        ];
    }

    public function dispatch(ErasureRequest $request, float $deadline): ErasureRequest
    {
        $request->forceFill(['status' => ErasureStatus::InProgress])->save();
        $this->recordLocalAck(request: $request);
        $commands = LifecycleCommand::query()->where('request_id', $request->id)->where('version', $request->version)->orderBy('owner')->get();
        foreach ($commands as $command) {
            if (! in_array($command->status, ['pending', 'dispatched'], true)) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                $command->forceFill(['checkpoint' => ['phase' => 'interrupted', 'attempt' => $command->attempts, 'at' => now()->toIso8601String()]])->save();
                throw new LogicException('Erasure time budget exhausted; retry.');
            }
            $attempt = $command->attempts + 1;
            $command->forceFill([
                'status' => 'dispatched',
                'attempts' => $attempt,
                'dispatched_at' => $command->dispatched_at ?? now(),
                'checkpoint' => ['phase' => 'dispatched', 'attempt' => $attempt, 'at' => now()->toIso8601String()],
            ])->save();
        }

        return $this->finish(request: $request->refresh());
    }

    /** @return list<array{owner: string, command_id: string, version: int, status: string}> */
    private function commandViews(ErasureRequest $request): array
    {
        $views = [];
        foreach (LifecycleOwners::commanded() as $owner) {
            $command = $this->command(request: $request, owner: $owner);
            if ($command === null) {
                continue;
            }
            $views[] = [
                'owner' => $command->owner,
                'command_id' => $command->id,
                'version' => $command->version,
                'status' => $command->status,
            ];
        }

        return $views;
    }

    /** @return list<string> */
    public function pendingOwners(ErasureRequest $request): array
    {
        $pending = [];
        foreach (LifecycleOwners::commanded() as $owner) {
            $command = $this->command(request: $request, owner: $owner);
            if ($command === null || ! in_array($command->status, LifecycleOwners::TERMINAL, true) || $command->version !== $request->version) {
                $pending[] = $owner;
            }
        }

        return $pending;
    }

    private function pinCommands(ErasureRequest $request, int $version): void
    {
        foreach (LifecycleOwners::commanded() as $owner) {
            LifecycleCommand::query()->create([
                'request_id' => $request->id,
                'owner' => $owner,
                'version' => $version,
                'status' => 'pending',
                'attempts' => 0,
            ]);
        }
    }

    private function recordLocalAck(ErasureRequest $request): void
    {
        $command = $this->command(request: $request, owner: LifecycleOwners::LOCAL);
        if ($command === null || in_array($command->status, LifecycleOwners::TERMINAL, true)) {
            return;
        }
        $report = ($this->retention ?? app(AuditRetention::class))->erase(subjectUserId: $request->subject_user_id);
        if ($report->action !== 'retain') {
            return;
        }
        if (LifecycleAcknowledgement::query()->where('command_id', $command->id)->where('version', $command->version)->exists()) {
            return;
        }
        $ack = new LifecycleAcknowledgement;
        $ack->forceFill([
            'request_id' => $request->id,
            'command_id' => $command->id,
            'owner' => LifecycleOwners::LOCAL,
            'version' => $command->version,
            'disposition' => 'retained',
            'created_at' => now(),
        ])->save();
        $command->forceFill([
            'status' => 'retained',
            'disposition' => 'retained',
            'acknowledged_at' => now(),
            'checkpoint' => ['phase' => 'local', 'attempt' => $command->attempts, 'at' => now()->toIso8601String()],
        ])->save();
    }

    private function finish(ErasureRequest $request): ErasureRequest
    {
        return DB::transaction(function () use ($request): ErasureRequest {
            /** @var ErasureRequest $locked */
            $locked = ErasureRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status === ErasureStatus::Completed) {
                return $locked;
            }
            $pending = $this->pendingOwners(request: $locked);
            if ($pending !== []) {
                $blocked = LifecycleCommand::query()->where('request_id', $locked->id)->where('version', $locked->version)->whereIn('status', ['held', 'blocked', 'uncertain'])->exists();
                $locked->forceFill(['status' => $blocked ? ErasureStatus::Blocked : ErasureStatus::Pending])->save();

                return $locked;
            }
            $reports = [];
            foreach (LifecycleOwners::commanded() as $owner) {
                $command = $this->command(request: $locked, owner: $owner);
                $reports[$owner] = ['action' => $command?->disposition ?? 'retained', 'counts' => [], 'retention_basis' => $owner === LifecycleOwners::LOCAL ? 'DP-08 §0.3: история аудита переживает удаление данных для доказательства исполнения.' : null];
            }
            $this->audit->write(new AuditRecord(
                action: 'privacy.erasure.completed',
                actorId: $locked->requested_by,
                schoolId: $locked->school_id,
                objectType: 'erasure_request',
                objectId: $locked->id,
                payload: ['subject_user_id' => $locked->subject_user_id, 'version' => $locked->version, 'reports' => $reports],
            ));
            $locked->forceFill(['reports' => $reports, 'status' => ErasureStatus::Completed, 'completed_at' => now()])->save();

            return $locked;
        });
    }

    private function command(ErasureRequest $request, string $owner): ?LifecycleCommand
    {
        /** @var LifecycleCommand|null $command */
        $command = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', $owner)->where('version', $request->version)->first();

        return $command;
    }

    private function storeSubjectEvidence(ErasureRequest $request, LifecycleCommand $command, string $disposition, string $deletedAt): void
    {
        $exists = DB::table('lifecycle_subject_evidence')->where('subject_id', $request->subject_user_id)->where('version', $command->version)->exists();
        if ($exists) {
            return;
        }
        DB::table('lifecycle_subject_evidence')->insert([
            'id' => (string) Str::uuid(),
            'subject_id' => $request->subject_user_id,
            'command_id' => $command->id,
            'version' => $command->version,
            'disposition' => $disposition,
            'deleted_at' => $deletedAt,
            'created_at' => now(),
        ]);
    }

    /** @param list<string> $entryIds */
    private function storeDirectory(LifecycleCommand $command, int $version, array $entryIds): void
    {
        DB::table('lifecycle_directory_entries')->where('current', true)->update(['current' => false]);
        DB::table('lifecycle_directory_entries')->insert([
            'id' => (string) Str::uuid(),
            'command_id' => $command->id,
            'version' => $version,
            'entry_ids' => json_encode(array_values($entryIds), JSON_THROW_ON_ERROR),
            'current' => true,
            'created_at' => now(),
        ]);
    }

    /** @return array{command_id: string, version: int, disposition: string, state: string} */
    private function outcome(LifecycleCommand $command, ErasureRequest $request, string $disposition): array
    {
        return [
            'command_id' => $command->id,
            'version' => $command->version,
            'disposition' => $disposition,
            'state' => $request->status->value,
        ];
    }
}
