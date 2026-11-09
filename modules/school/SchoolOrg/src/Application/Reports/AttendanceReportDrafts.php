<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use Contingent\Contracts\ClassRosterIntervals;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Wire\Contracts\SchemaValidator;
use JsonException;
use LogicException;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceSourceFrontier;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunities;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermSessionInventory;

/**
 * Pure T.1 data transformations. No source reads, authorization, persistence or confirmation effects.
 * A document revision here is a candidate; the future owning writer must serialize admission and storage.
 */
final class AttendanceReportDrafts
{
    private const TEMPLATE_SHA256 = '8b90e6a7f77b661ca0460099bf9734fcc82a6e23ec6cdd9b2cb989aba6ddc108';

    private const SCHEMA_SHA256 = '3f4ef7b68ac135eb5a7681b02a5a54ac74df34f3935a615da51ebb5110877d3c';

    private const MAX_COUNT = 9007199254740991;

    private const STATUS_COUNTS = ['present', 'late', 'remote', 'absent', 'excused'];

    private SchemaValidator $schema;

    /** @var array<string, mixed> */
    private array $template;

    public function __construct()
    {
        $directory = dirname(__DIR__, 3).'/resources/reports/class-term-attendance/v1';
        $template = $this->releaseFile($directory.'/template.json', self::TEMPLATE_SHA256);
        $this->releaseFile($directory.'/report.schema.json', self::SCHEMA_SHA256);
        $this->template = json_decode($template, true, flags: JSON_THROW_ON_ERROR);
        $this->schema = new SchemaValidator($directory);
    }

    /**
     * Prepare an unverified candidate with missing sources; IDs and scope are not authority facts.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public function prepare(array $scope, string $documentId, string $authorId): array
    {
        $sources = [];
        foreach ([
            'context' => ['SchoolOrg', 'context', 'SchoolReader.get; SchoolClassReader.get; JournalSubjectReader.term/yearPeriod; ScheduleSource.calendar', 'versioned_class_term_calendar_snapshot_missing'],
            'roster' => ['Contingent', 'student_interval', 'JournalStudentReader.enrolledAmong; ActiveStudentRoster.forClass; ContingentSourceCheckpoints.observe', 'historical_roster_baseline_and_frontier_missing'],
            'attendance' => ['Journal', 'student_session', 'SchoolJournalAnalyticsReader.dailyMetrics; JournalSourceCheckpoints.observe', 'class_term_held_opportunities_and_closure_missing'],
        ] as $key => [$owner, $unit, $port, $gap]) {
            $sources[$key] = [
                'owner' => $owner, 'existing_port' => $port, 'missing_input' => $gap,
                'returned_scope' => null, 'validity' => 'unknown', 'availability' => 'missing',
                'source_revision' => null, 'checkpoint' => null, 'observed_at' => null, 'fetched_at' => null,
                'completeness' => 'unknown', 'coverage' => ['from' => null, 'to' => null, 'gaps' => [$gap]], 'unit' => $unit,
            ];
        }
        $document = [
            'contract_version' => $this->template['contract_version'], 'evidence_kind' => 'illustrative',
            'template' => ['key' => $this->template['template_key'], 'version' => 1, 'sha256' => self::TEMPLATE_SHA256],
            'document' => ['id' => $documentId, 'revision' => 1, 'predecessor_sha256' => null, 'state' => 'draft', 'content_sha256' => str_repeat('0', 64)],
            'scope' => $scope, 'sources' => $sources,
            'counts' => array_fill_keys([...self::STATUS_COUNTS, 'expected', 'unmarked', 'held_sessions', 'cancelled_sessions', 'unresolved_planned_sessions'], null),
            'metric' => $this->incompleteMetric(), 'author_assertions' => [], 'ai_inferences' => [],
            'policy_inputs' => array_fill_keys(['processing_basis_ref', 'retention_policy_revision', 'subject_map_revision', 'hold_policy_ref', 'preview_policy_revision'], null),
            'audit' => ['author_id' => $authorId, 'editor_ids' => [], 'author_confirmation' => null, 'review' => null],
            'source_binding_sha256' => str_repeat('0', 64), 'preview' => null, 'school_approval' => null, 'files_export' => null,
        ];
        $this->assertSchema($document);
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /** Owner metadata observation only; whole context and attendance remain incomplete. No authority admission.
     * @return array<string, mixed>
     */
    public function prepareObservedContext(ClassTermContext $context, string $documentId, string $authorId): array
    {
        $document = $this->prepare($context->reportScope(), $documentId, $authorId);
        $document['evidence_kind'] = 'owner_observation';
        $document['sources']['context'] = $context->reportSource();
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /** Pure envelope mapping; the owning source reader must perform current admission before sensitive IO.
     * @return array<string, mixed>
     */
    public function prepareObservedRoster(ClassTermContext $context, ClassRosterIntervals $roster, string $documentId, string $authorId): array
    {
        if ($context->revision !== $roster->context->revision || $context->selection->ids() !== $roster->context->selection->ids()) {
            $this->reject('/sources/roster', 'roster_context_binding_mismatch');
        }
        $document = $this->prepareObservedContext($context, $documentId, $authorId);
        $document['sources']['roster'] = $roster->reportSource();
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /** Pure composite context binding; no individual memberships enter the document. */
    public function prepareObservedGroupMemberships(ClassTermContext $context, ClassTermGroupMembershipIntervals $memberships, string $documentId, string $authorId): array
    {
        if ($memberships->teaching->context->selection->ids() !== $context->selection->ids()
            || $memberships->teaching->context->revision !== $context->revision) {
            $this->reject('/sources/context', 'membership_context_binding_mismatch');
        }
        $document = $this->prepareObservedContext($context, $documentId, $authorId);
        $document['sources']['context'] = $memberships->reportSource();
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /** Pure source binding; does not disclose session IDs/rows or infer opportunities/counts. */
    public function prepareObservedSessions(ClassTermContext $context, ClassTermSessionInventory $inventory, string $documentId, string $authorId): array
    {
        if ($inventory->selection->ids() !== $context->selection->ids()
            || $inventory->contextRevision !== $context->revision
            || $inventory->startsOn !== $context->facts['term']['starts_on']
            || $inventory->endsOn !== $context->facts['term']['ends_on']) {
            $this->reject('/sources/attendance', 'session_context_binding_mismatch');
        }
        $document = $this->prepareObservedContext($context, $documentId, $authorId);
        $document['sources']['attendance'] = $inventory->reportSource();
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /**
     * Bind M1-M6 owner source frontiers and materialization closure without inferring counts.
     *
     * @return array<string, mixed>
     */
    public function prepareObservedSourceFrontiers(
        ClassTermContext $context,
        AttendanceSourceFrontier $schoolOrgFrontier,
        AttendanceSourceFrontier $contingentFrontier,
        AttendanceMaterializationClosure $closure,
        string $documentId,
        string $authorId,
    ): array {
        $this->assertFrontierBindings($context, $schoolOrgFrontier, $contingentFrontier, $closure);
        $document = $this->prepareObservedContext($context, $documentId, $authorId);
        $document['sources']['context'] = $closure->reportContextSource($schoolOrgFrontier);
        $document['sources']['roster'] = $contingentFrontier->reportSource();
        $document['sources']['attendance'] = $closure->reportAttendanceSource();
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /**
     * Bind M1-M7 source frontiers, materialization closure and exact attendance opportunities/counts.
     * Never infers expected=0 from empty partial sources and never averages daily fractions.
     *
     * @return array<string, mixed>
     */
    public function prepareCalculatedAttendance(
        ClassTermContext $context,
        AttendanceSourceFrontier $schoolOrgFrontier,
        AttendanceSourceFrontier $contingentFrontier,
        AttendanceMaterializationClosure $closure,
        ClassTermAttendanceOpportunities $opportunities,
        string $documentId,
        string $authorId,
    ): array {
        $this->assertOpportunityBindings($context, $schoolOrgFrontier, $contingentFrontier, $closure, $opportunities);
        $document = $this->prepareObservedContext($context, $documentId, $authorId);

        return $this->applyCalculatedBindings($document, $schoolOrgFrontier, $contingentFrontier, $closure, $opportunities);
    }

    /**
     * Reconcile an existing draft revision after source correction, deletion or materialization update.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public function reconcileCalculatedAttendance(
        array $document,
        int $expectedRevision,
        string $editorId,
        ClassTermContext $context,
        AttendanceSourceFrontier $schoolOrgFrontier,
        AttendanceSourceFrontier $contingentFrontier,
        AttendanceMaterializationClosure $closure,
        ClassTermAttendanceOpportunities $opportunities,
    ): array {
        $this->assertDocument($document);
        if ($document['document']['revision'] !== $expectedRevision) {
            $this->reject('/document/revision', 'stale_revision');
        }
        if ($expectedRevision >= self::MAX_COUNT) {
            $this->reject('/document/revision', 'revision_limit');
        }
        $this->assertOpportunityBindings($context, $schoolOrgFrontier, $contingentFrontier, $closure, $opportunities);
        $next = $document;
        $next['scope'] = $context->reportScope();
        $next['document'] = [
            ...$document['document'],
            'revision' => $expectedRevision + 1,
            'predecessor_sha256' => $document['document']['content_sha256'],
            'state' => 'draft',
        ];
        $next['audit']['editor_ids'] = array_values(array_unique([...$document['audit']['editor_ids'], $editorId]));
        sort($next['audit']['editor_ids'], SORT_STRING);
        $next['audit']['author_confirmation'] = null;
        $next['audit']['review'] = null;
        $next['preview'] = null;

        return $this->applyCalculatedBindings($next, $schoolOrgFrontier, $contingentFrontier, $closure, $opportunities);
    }

    /**
     * Only attributed author assertions can be edited here. Source facts are never a user patch.
     * This expected-revision check is pure; it does not provide a concurrent persistence fence.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function revise(array $document, int $expectedRevision, string $editorId, array $changes): array
    {
        $this->assertDocument($document);
        if ($document['document']['revision'] !== $expectedRevision) {
            $this->reject('/document/revision', 'stale_revision');
        }
        if ($expectedRevision >= self::MAX_COUNT) {
            $this->reject('/document/revision', 'revision_limit');
        }
        if (array_diff(array_keys($changes), ['author_assertions']) !== [] || $changes === []) {
            $this->reject('', 'author_assertions_only');
        }
        $old = array_column($document['author_assertions'], null, 'id');
        $next = $document;
        $next['author_assertions'] = $changes['author_assertions'];
        $next['document'] = [
            ...$document['document'], 'revision' => $expectedRevision + 1,
            'predecessor_sha256' => $document['document']['content_sha256'], 'state' => 'draft',
        ];
        $next['audit']['editor_ids'] = array_values(array_unique([...$document['audit']['editor_ids'], $editorId]));
        sort($next['audit']['editor_ids'], SORT_STRING);
        $next['audit']['author_confirmation'] = null;
        $next['audit']['review'] = null;
        $next['preview'] = null;
        $this->assertSchema($next);
        foreach ($next['author_assertions'] as $assertion) {
            if (($old[$assertion['id']] ?? null) === $assertion) {
                continue;
            }
            if ($assertion['actor_id'] !== $editorId || ! in_array($assertion['resolution'], ['unresolved', 'excluded_from_document'], true)) {
                $this->reject('/author_assertions', 'assertion_attribution_or_resolution');
            }
        }
        $next = $this->seal($next);
        $this->assertDocument($next);

        return $next;
    }

    /** @param array<string, mixed> $document */
    public function preview(array $document, DateTimeImmutable $now): AttendanceReportPreview
    {
        $this->assertDocument($document);
        // Body fields, policy references and hashes cannot qualify an owning read or human permission.
        $blockers = ['school_report_admission_unavailable', 'class_term_source_read_unqualified'];
        foreach ($document['sources'] as $key => $source) {
            if (! $this->completeSource($source)) {
                $blockers[] = $key.'_source_incomplete_or_not_current';
            }
            if ($source['fetched_at'] !== null && $this->instant($source['fetched_at']) > $now) {
                $blockers[] = $key.'_source_observation_in_future';
            }
        }
        foreach ($document['policy_inputs'] as $key => $value) {
            if ($value === null) {
                $blockers[] = $key.'_missing';
            }
        }
        if ($document['scope']['audience']['assignment_revision'] === null) {
            $blockers[] = 'audience_assignment_revision_missing';
        }
        if ($document['metric']['status'] === 'incomplete') {
            $blockers[] = 'attendance_metric_incomplete';
        }
        $localToday = $now->setTimezone(new DateTimeZone($document['scope']['timezone']))->format('Y-m-d');
        if ($document['scope']['ends_on'] >= $localToday) {
            $blockers[] = 'term_not_ended';
        }
        if ($document['audit']['author_confirmation'] === null) {
            $blockers[] = 'author_confirmation_missing';
        }
        if (($document['audit']['review']['result'] ?? null) !== 'accepted') {
            $blockers[] = 'accepted_review_missing';
        }
        foreach ($document['author_assertions'] as $assertion) {
            if ($assertion['kind'] === 'correction_request' && $assertion['resolution'] === 'unresolved') {
                $blockers[] = 'unresolved_correction';
            }
        }
        foreach ($document['ai_inferences'] as $inference) {
            if ($inference['accepted_by'] === null) {
                $blockers[] = 'unreviewed_ai_inference';
            }
        }
        if ($document['preview'] !== null && $this->instant($document['preview']['expires_at']) <= $now) {
            $blockers[] = 'preview_expired';
        }
        $blockers = array_values(array_unique($blockers));
        sort($blockers, SORT_STRING);

        return new AttendanceReportPreview($document, $blockers);
    }

    /** @param array<string, mixed> $document */
    private function assertSchema(array $document): void
    {
        $this->assertNativeData($document);
        try {
            json_encode($document, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->reject('', 'invalid_json');
        }
        $violations = $this->schema->validate($document, SchemaValidator::BASE.'report.schema.json');
        if ($violations !== []) {
            throw new InvalidAttendanceReport($violations);
        }
    }

    private function assertNativeData(mixed $value, int $depth = 0): void
    {
        if ($depth > 512) {
            $this->reject('', 'invalid_native_value');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->assertNativeData($item, $depth + 1);
            }
        } elseif ($value !== null && ! is_string($value) && ! is_int($value) && ! is_bool($value)) {
            // JSON Schema regards 1.0 as an integer; native arithmetic/canonical bindings require PHP integers.
            // Reject objects before encoding too: no magic serialization or array access on an object.
            $this->reject('', 'invalid_native_value');
        }
    }

    /** @param array<string, mixed> $document */
    private function assertDocument(array $document): void
    {
        $this->assertSchema($document);
        if ($document['document']['state'] === 'approved' || $document['school_approval'] !== null || $document['files_export'] !== null) {
            $this->reject('', 'effect_outside_draft_scope');
        }
        $scope = $document['scope'];
        if ($scope['starts_on'] >= $scope['ends_on']) {
            $this->reject('/scope', 'term_date_order');
        }
        if (! in_array($scope['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            $this->reject('/scope/timezone', 'iana_timezone_required');
        }
        if ($scope['audience']['school_id'] !== $scope['school_id']) {
            $this->reject('/scope/audience/school_id', 'school_mismatch');
        }
        foreach ($document['sources'] as $key => $source) {
            $pointer = '/sources/'.$key;
            if ($source['returned_scope'] !== null) {
                foreach ($source['returned_scope'] as $field => $value) {
                    if ($value !== $scope[$field]) {
                        $this->reject($pointer.'/returned_scope', 'scope_mismatch');
                    }
                }
            }
            if ($source['availability'] === 'available' && ($source['returned_scope'] === null || $source['fetched_at'] === null)) {
                $this->reject($pointer, 'unbound_available_source');
            }
            $coverage = $source['coverage'];
            if ($coverage['from'] !== null && $coverage['to'] !== null && $coverage['from'] > $coverage['to']) {
                $this->reject($pointer.'/coverage', 'coverage_date_order');
            }
            if ($source['completeness'] === 'complete' && ($coverage['from'] !== $scope['starts_on'] || $coverage['to'] !== $scope['ends_on'])) {
                $this->reject($pointer.'/coverage', 'inexact_term_coverage');
            }
            if ($source['observed_at'] !== null && $source['fetched_at'] !== null && $this->instant($source['observed_at']) > $this->instant($source['fetched_at'])) {
                $this->reject($pointer, 'observation_after_fetch');
            }
        }
        $metric = $this->metric($document['counts'], $this->completeSources($document['sources']));
        foreach ($metric as $key => $value) {
            if ($document['metric'][$key] !== $value) {
                $this->reject('/metric/'.$key, 'metric_mismatch');
            }
        }
        $revision = $document['document']['revision'];
        if ($revision > self::MAX_COUNT || (($revision === 1) !== ($document['document']['predecessor_sha256'] === null))) {
            $this->reject('/document', 'invalid_revision_predecessor');
        }
        if (! hash_equals($document['source_binding_sha256'], $this->hash($document['sources']))) {
            $this->reject('/source_binding_sha256', 'source_binding_mismatch');
        }
        if (! hash_equals($document['document']['content_sha256'], $this->contentHash($document))) {
            $this->reject('/document/content_sha256', 'content_hash_mismatch');
        }
        $confirmation = $document['audit']['author_confirmation'];
        if ($confirmation !== null && ($confirmation['actor_id'] !== $document['audit']['author_id'] || $confirmation['document_sha256'] !== $document['document']['content_sha256'])) {
            $this->reject('/audit/author_confirmation', 'author_confirmation_mismatch');
        }
        $review = $document['audit']['review'];
        if ($review !== null && ($review['document_sha256'] !== $document['document']['content_sha256'] || $review['source_binding_sha256'] !== $document['source_binding_sha256'])) {
            $this->reject('/audit/review', 'review_binding_mismatch');
        }
        $preview = $document['preview'];
        if ($preview !== null && ($this->instant($preview['issued_at']) >= $this->instant($preview['expires_at']) || ! hash_equals($preview['binding_sha256'], $this->previewHash($document)))) {
            $this->reject('/preview', 'preview_binding_or_expiry_mismatch');
        }
        foreach (['author_assertions', 'ai_inferences'] as $field) {
            if (count(array_unique(array_column($document[$field], 'id'))) !== count($document[$field])) {
                $this->reject('/'.$field, 'duplicate_provenance_id');
            }
        }
    }

    /** @param array<string, mixed> $counts @return array<string, mixed> */
    private function metric(array $counts, bool $sourcesComplete): array
    {
        $keys = [...self::STATUS_COUNTS, 'unmarked'];
        $sum = array_sum(array_map(static fn (string $key): int => $counts[$key] ?? 0, $keys));
        if ($sum > self::MAX_COUNT || ($counts['expected'] !== null && $sum > $counts['expected'])) {
            $this->reject('/counts', 'opportunity_total_exceeded');
        }
        $allKnown = ! in_array(null, array_intersect_key($counts, array_flip([...$keys, 'expected'])), true);
        if ($allKnown && $sum !== $counts['expected']) {
            $this->reject('/counts', 'opportunity_total_mismatch');
        }
        if ($counts['held_sessions'] === 0 && ($counts['expected'] ?? 0) > 0) {
            $this->reject('/counts', 'opportunities_without_held_sessions');
        }
        if (! $sourcesComplete || ! $allKnown || $counts['unmarked'] !== 0
            || $counts['held_sessions'] === null || $counts['cancelled_sessions'] === null || $counts['unresolved_planned_sessions'] !== 0) {
            return $this->incompleteMetric();
        }
        $n = $counts['present'] + $counts['late'] + $counts['remote'];
        $d = $counts['expected'];
        $percent = null;
        if ($d > 0) {
            // Long division to four ratio decimals: no N*10000 overflow and no floating point.
            $scaled = intdiv($n, $d);
            $remainder = $n % $d;
            for ($i = 0; $i < 4; $i++) {
                $remainder *= 10;
                $scaled = $scaled * 10 + intdiv($remainder, $d);
                $remainder %= $d;
            }
            $scaled += (int) ($remainder * 2 >= $d);
            $percent = intdiv($scaled, 100).'.'.str_pad((string) ($scaled % 100), 2, '0', STR_PAD_LEFT);
        }

        return [...$this->incompleteMetric(), 'numerator' => $n, 'denominator' => $d, 'percent' => $percent, 'status' => $d === 0 ? 'not_applicable' : 'calculated'];
    }

    /** @return array<string, mixed> */
    private function incompleteMetric(): array
    {
        return ['key' => $this->template['metric_key'], 'numerator' => null, 'denominator' => null, 'percent' => null, 'status' => 'incomplete', 'rounding' => 'decimal_half_up_2'];
    }

    /** @param array<string, mixed> $source */
    private function completeSource(array $source): bool
    {
        return $source['availability'] === 'available' && $source['completeness'] === 'complete' && $source['validity'] === 'current'
            && $source['source_revision'] !== null && $source['checkpoint'] !== null && $source['coverage']['gaps'] === [];
    }

    /** @param array<string, array<string, mixed>> $sources */
    private function completeSources(array $sources): bool
    {
        foreach ($sources as $source) {
            if (! $this->completeSource($source)) {
                return false;
            }
        }

        return true;
    }

    private function assertFrontierBindings(
        ClassTermContext $context,
        AttendanceSourceFrontier $schoolOrgFrontier,
        AttendanceSourceFrontier $contingentFrontier,
        AttendanceMaterializationClosure $closure,
    ): void {
        $startsOn = $context->facts['term']['starts_on'];
        $endsOn = $context->facts['term']['ends_on'];
        if ($schoolOrgFrontier->owner !== 'SchoolOrg'
            || $schoolOrgFrontier->selection->ids() !== $context->selection->ids()
            || $schoolOrgFrontier->contextRevision !== $context->revision
            || $schoolOrgFrontier->startsOn !== $startsOn
            || $schoolOrgFrontier->endsOn !== $endsOn) {
            $this->reject('/sources/context', 'schoolorg_frontier_context_binding_mismatch');
        }
        if ($contingentFrontier->owner !== 'Contingent'
            || $contingentFrontier->selection->ids() !== $context->selection->ids()
            || $contingentFrontier->contextRevision !== $context->revision
            || $contingentFrontier->startsOn !== $startsOn
            || $contingentFrontier->endsOn !== $endsOn) {
            $this->reject('/sources/roster', 'contingent_frontier_context_binding_mismatch');
        }
        if ($closure->selection->ids() !== $context->selection->ids()
            || $closure->contextRevision !== $context->revision
            || $closure->startsOn !== $startsOn
            || $closure->endsOn !== $endsOn) {
            $this->reject('/sources/attendance', 'closure_context_binding_mismatch');
        }
    }

    private function assertOpportunityBindings(
        ClassTermContext $context,
        AttendanceSourceFrontier $schoolOrgFrontier,
        AttendanceSourceFrontier $contingentFrontier,
        AttendanceMaterializationClosure $closure,
        ClassTermAttendanceOpportunities $opportunities,
    ): void {
        $this->assertFrontierBindings($context, $schoolOrgFrontier, $contingentFrontier, $closure);
        if ($opportunities->selection->ids() !== $context->selection->ids()
            || $opportunities->contextRevision !== $context->revision
            || $opportunities->teachingRevision !== $closure->teachingRevision
            || $opportunities->membershipRevision !== $schoolOrgFrontier->sourceRevision
            || $opportunities->rosterRevision !== $contingentFrontier->sourceRevision
            || $opportunities->schoolOrgFrontierRevision !== $schoolOrgFrontier->revision
            || $opportunities->contingentFrontierRevision !== $contingentFrontier->revision
            || $opportunities->materializationClosureRevision !== $closure->revision
            || $opportunities->sessionInventoryRevision !== $closure->sessionInventoryRevision
            || $opportunities->startsOn !== $context->facts['term']['starts_on']
            || $opportunities->endsOn !== $context->facts['term']['ends_on']) {
            $this->reject('/sources/attendance', 'opportunity_source_binding_mismatch');
        }
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function applyCalculatedBindings(
        array $document,
        AttendanceSourceFrontier $schoolOrgFrontier,
        AttendanceSourceFrontier $contingentFrontier,
        AttendanceMaterializationClosure $closure,
        ClassTermAttendanceOpportunities $opportunities,
    ): array {
        $document['sources']['context'] = $closure->reportContextSource($schoolOrgFrontier);
        $document['sources']['roster'] = $contingentFrontier->reportSource();
        $document['sources']['attendance'] = $opportunities->reportAttendanceSource();
        $sourcesComplete = $this->completeSources($document['sources']);
        $counts = $opportunities->reportCounts();
        if (! $sourcesComplete && $counts['expected'] === 0) {
            // Never infer a zero denominator from empty partial sources.
            $document['counts'] = array_fill_keys(
                [...self::STATUS_COUNTS, 'expected', 'unmarked', 'held_sessions', 'cancelled_sessions', 'unresolved_planned_sessions'],
                null,
            );
        } else {
            $document['counts'] = $counts;
        }
        $document['metric'] = $this->metric($document['counts'], $sourcesComplete);
        $document = $this->seal($document);
        $this->assertDocument($document);

        return $document;
    }

    /** @param array<string, mixed> $document @return array<string, mixed> */
    private function seal(array $document): array
    {
        $document['source_binding_sha256'] = $this->hash($document['sources']);
        $document['document']['content_sha256'] = $this->contentHash($document);

        return $document;
    }

    /** @param array<string, mixed> $document */
    private function contentHash(array $document): string
    {
        $body = array_intersect_key($document, array_flip(['contract_version', 'template', 'scope', 'counts', 'metric', 'author_assertions', 'ai_inferences', 'policy_inputs', 'source_binding_sha256']));
        $body['document_identity'] = array_intersect_key($document['document'], array_flip(['id', 'revision', 'predecessor_sha256']));
        $body['author_id'] = $document['audit']['author_id'];
        $body['editor_ids'] = $document['audit']['editor_ids'];

        return $this->hash($body);
    }

    /** @param array<string, mixed> $document */
    private function previewHash(array $document): string
    {
        return $this->hash([
            'document_id' => $document['document']['id'], 'revision' => $document['document']['revision'], 'content_sha256' => $document['document']['content_sha256'],
            'template' => $document['template'], 'source_binding_sha256' => $document['source_binding_sha256'], 'scope' => $document['scope'],
            'author_confirmation' => $document['audit']['author_confirmation'], 'review' => $document['audit']['review'], 'policy_inputs' => $document['policy_inputs'],
            'preview' => array_intersect_key($document['preview'], array_flip(['id', 'operation_id', 'effect', 'actor_id', 'acting_as', 'issued_at', 'expires_at'])),
        ]);
    }

    /**
     * The reviewed schema permits only ASCII object keys, strings, safe integers and null (no floats).
     * In that bounded domain sorted compact UTF-8 agrees with T.1 JCS. This is not a general JCS codec.
     *
     * @param  array<string, mixed>  $value
     */
    private function hash(array $value): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    ksort($value, SORT_STRING);
                }
                $value = array_map($sort, $value);
            }

            return $value;
        };

        return hash('sha256', json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
    }

    private function instant(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value);
    }

    private function releaseFile(string $path, string $expectedHash): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new LogicException('Attendance report release is unavailable.');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false || ! hash_equals($expectedHash, hash('sha256', $bytes))) {
            throw new LogicException('Attendance report release integrity failed.');
        }

        return $bytes;
    }

    private function reject(string $pointer, string $reason): never
    {
        throw new InvalidAttendanceReport([['pointer' => $pointer, 'reason' => $reason]]);
    }
}
