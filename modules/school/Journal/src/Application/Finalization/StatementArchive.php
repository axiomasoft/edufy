<?php

declare(strict_types=1);

namespace Journal\Application\Finalization;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\FinalizedStatement;
use Journal\Domain\Models\FinalizedStatementEntry;
use Journal\Domain\Models\Mark;

/** Captures complete statements in the same transaction as the human finalization. */
final readonly class StatementArchive
{
    public function __construct(private TenantContext $tenant, private JournalPolicy $policy, private AttachFile $files, private ArchiveAttachments $archives) {}

    /**
     * @param  list<array{student_id:string,class_subject_id:string}>  $composition
     * @param  callable(): non-empty-list<Mark>  $finalize
     */
    public function finalize(array $composition, string $periodId, string $kind, string $actorId, string $key, callable $finalize, ?string $signatureRef = null): FinalizedStatement
    {
        if (trim($key) === '' || strlen($key) > 200 || $composition === []) {
            throw new JournalException('Statement requires composition and an idempotency key.');
        }
        usort($composition, fn (array $a, array $b): int => [$a['student_id'], $a['class_subject_id']] <=> [$b['student_id'], $b['class_subject_id']]);
        $identities = array_map(fn (array $row): string => $row['student_id'].':'.$row['class_subject_id'], $composition);
        if (count(array_unique($identities)) !== count($identities)) {
            throw new JournalException('Duplicate statement row.');
        }
        foreach ($composition as $row) {
            $this->policy->write(actorId: $actorId, subjectId: $row['class_subject_id']);
        }
        $hash = hash('sha256', json_encode([$composition, $periodId, $kind, $actorId, $signatureRef], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($composition, $periodId, $kind, $actorId, $key, $hash, $finalize, $signatureRef): FinalizedStatement {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['statement:'.$this->tenant->key()->storedId().':'.$key]);
            $existing = FinalizedStatement::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ($existing->request_hash !== $hash) {
                    throw new JournalException('Idempotency key payload mismatch.');
                }

                return $existing;
            }
            // A different key for the same marks must serialize before the uniqueness check.
            foreach ($composition as $row) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['final-mark:'.$row['student_id'].':'.$row['class_subject_id'].':'.$periodId.':'.$kind]);
            }
            $marks = $finalize();
            $entries = array_map(fn (Mark $mark): array => ['student_id' => $mark->student_id, 'class_subject_id' => $mark->class_subject_id, 'captured_mark_id' => $mark->id, 'mark_id' => $mark->id, 'value' => $mark->value, 'scale_id' => $mark->scale_id], $marks);

            return $this->store(entries: $entries, periodId: $periodId, kind: $kind, actorId: $actorId, key: $key, hash: $hash, signatureRef: $signatureRef);
        });
    }

    public function correct(Mark $before, Mark $after, string $actorId): void
    {
        $ids = FinalizedStatementEntry::query()->where('captured_mark_id', $before->id)->orderBy('statement_id')->pluck('statement_id');
        foreach ($ids as $id) {
            $old = FinalizedStatement::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (FinalizedStatement::query()->where('revises_statement_id', $old->id)->exists()) {
                continue; // Only revise the current leaf of each statement chain.
            }
            $entries = [];
            foreach (FinalizedStatementEntry::query()->where('statement_id', $old->id)->orderBy('student_id')->orderBy('class_subject_id')->get() as $entry) {
                $changed = $entry->captured_mark_id === $before->id;
                $entries[] = ['student_id' => $entry->student_id, 'class_subject_id' => $entry->class_subject_id, 'captured_mark_id' => $changed ? $after->id : $entry->captured_mark_id, 'mark_id' => $changed ? $after->id : $entry->mark_id, 'value' => $changed ? $after->value : $entry->value, 'scale_id' => $entry->scale_id];
            }
            $this->store(entries: $entries, periodId: $old->period_id, kind: $old->kind, actorId: $actorId, key: 'correction:'.$old->id.':'.$after->id, hash: hash('sha256', $old->id.':'.$after->id), revises: $old);
        }
    }

    /** @param list<array{student_id:string,class_subject_id:string,captured_mark_id:string,mark_id:string|null,value:string,scale_id:string}> $entries */
    private function store(array $entries, string $periodId, string $kind, string $actorId, string $key, string $hash, ?string $signatureRef = null, ?FinalizedStatement $revises = null): FinalizedStatement
    {
        usort($entries, fn (array $a, array $b): int => [$a['student_id'], $a['class_subject_id']] <=> [$b['student_id'], $b['class_subject_id']]);
        $captured = array_map(fn (array $entry): array => array_diff_key($entry, ['mark_id' => true]), $entries);
        $statement = FinalizedStatement::query()->create([
            'school_id' => $this->tenant->key()->storedId(), 'period_id' => $periodId, 'kind' => $kind,
            'composition_version' => hash('sha256', json_encode($captured, JSON_THROW_ON_ERROR)),
            'request_hash' => $hash, 'idempotency_key' => $key, 'entry_count' => count($entries),
            'finalized_by' => $actorId, 'finalized_at' => CarbonImmutable::now(),
            'signature_ref' => $signatureRef, 'revises_statement_id' => $revises?->id,
            // Personal-file archive: 50 years after completed education. An unknown end retains it.
            'archive_kind' => $revises->archive_kind ?? 'personal_file',
            'retention_anchor' => $revises?->retention_anchor, 'retain_until' => $revises?->retain_until,
        ]);
        foreach ($entries as $entry) {
            FinalizedStatementEntry::query()->create([...$entry, 'school_id' => $statement->school_id, 'statement_id' => $statement->id]);
        }
        if ($signatureRef !== null) {
            $this->files->attach(fileId: $signatureRef, attachableType: FinalizedStatement::class, attachableId: $statement->id);
        }
        $this->archives->archive(attachableType: FinalizedStatement::class, attachableId: $statement->id);

        return $statement;
    }
}
