<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\Reports;

use DateTimeImmutable;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Application\Reports\AttendanceReportDrafts;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;

/** Pure native behavior, with synthetic inputs; no owner source reads, authority or persistence qualification. */
final class AttendanceReportDraftTest extends ServiceTestCase
{
    private const EDITOR = '019a0000-0000-7000-8000-000000000099';

    public function test_prepares_a_missing_source_candidate_without_fabricating_counts_or_revisions(): void
    {
        $example = $this->fixture('draft-missing');
        $drafts = new AttendanceReportDrafts;
        $document = $drafts->prepare($example['scope'], $example['document']['id'], $example['audit']['author_id']);
        self::assertSame('draft', $document['document']['state']);
        self::assertSame(1, $document['document']['revision']);
        self::assertSame($example['template'], $document['template']);
        self::assertSame($example['metric'], $document['metric']);
        foreach ($document['sources'] as $source) {
            self::assertSame('missing', $source['availability']);
            self::assertNull($source['source_revision']);
            self::assertNull($source['checkpoint']);
            self::assertNull($source['observed_at']);
            self::assertNull($source['fetched_at']);
        }
        self::assertSame([null], array_values(array_unique($document['counts'], SORT_REGULAR)));
        $preview = $drafts->preview($document, $this->now());
        self::assertFalse($preview->confirmable);
        self::assertContains('school_report_admission_unavailable', $preview->blockers);
        self::assertContains('processing_basis_ref_missing', $preview->blockers);
        self::assertContains('retention_policy_revision_missing', $preview->blockers);
        self::assertNull($preview->document['preview']);
        self::assertNull($preview->document['school_approval']);
        self::assertNull($preview->document['files_export']);
    }

    public static function retainedExamples(): array
    {
        return [['draft-missing'], ['draft-partial'], ['preview-blocked']];
    }

    #[DataProvider('retainedExamples')]
    public function test_accepts_the_retained_t1_examples_and_cross_language_hashes_without_authorizing_them(string $name): void
    {
        $document = $this->fixture($name);
        $result = (new AttendanceReportDrafts)->preview($document, $this->now());
        self::assertSame($document, $result->document);
        self::assertFalse($result->confirmable);
        self::assertContains('attendance_metric_incomplete', $result->blockers);
        if ($name === 'preview-blocked') {
            self::assertContains('preview_expired', $result->blockers);
            self::assertContains('unresolved_correction', $result->blockers);
        }
    }

    public static function arithmeticExamples(): array
    {
        $fixtures = json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/AttendanceReports/untrusted-complete-counts.json'), true, flags: JSON_THROW_ON_ERROR)['fixtures'];

        return array_column(array_map(static fn (array $fixture): array => [$fixture['id'], $fixture['document']], $fixtures), null, 0);
    }

    #[DataProvider('arithmeticExamples')]
    public function test_checks_exact_count_arithmetic_but_body_policy_and_source_claims_cannot_make_preview_confirmable(string $name, array $document): void
    {
        $result = (new AttendanceReportDrafts)->preview($document, $this->now());
        self::assertSame($document['metric'], $result->document['metric']);
        self::assertFalse($result->confirmable, $name);
        self::assertContains('school_report_admission_unavailable', $result->blockers);
        self::assertContains('class_term_source_read_unqualified', $result->blockers);
        self::assertNull($result->document['school_approval']);
    }

    public function test_author_assertion_edit_keeps_owner_counts_and_creates_a_new_candidate_revision(): void
    {
        $document = $this->fixture('draft-partial');
        $original = $document;
        $assertions = [...$document['author_assertions'], $this->assertion()];
        $next = (new AttendanceReportDrafts)->revise($document, 2, self::EDITOR, ['author_assertions' => $assertions]);
        self::assertSame($original, $document);
        self::assertSame($document['counts'], $next['counts']);
        self::assertSame($document['sources'], $next['sources']);
        self::assertSame($document['metric'], $next['metric']);
        self::assertSame(3, $next['document']['revision']);
        self::assertSame($document['document']['content_sha256'], $next['document']['predecessor_sha256']);
        self::assertNotSame($document['document']['content_sha256'], $next['document']['content_sha256']);
        self::assertSame([self::EDITOR], $next['audit']['editor_ids']);
        self::assertNull($next['audit']['review']);
        self::assertNull($next['audit']['author_confirmation']);
        self::assertNull($next['preview']);
        self::assertNull($next['school_approval']);
    }

    public function test_revision_after_review_discards_previous_preview_and_human_decisions(): void
    {
        $document = $this->fixture('draft-missing');
        // These are untrusted human decision claims, used only to check invalidation on edit.
        $document['audit']['author_confirmation'] = ['actor_id' => $document['audit']['author_id'], 'at' => '2026-11-05T12:00:00Z', 'document_sha256' => $document['document']['content_sha256']];
        $document['audit']['review'] = ['actor_id' => self::EDITOR, 'at' => '2026-11-05T12:01:00Z', 'document_sha256' => $document['document']['content_sha256'], 'source_binding_sha256' => $document['source_binding_sha256'], 'result' => 'accepted', 'comment' => null];
        $next = (new AttendanceReportDrafts)->revise($document, 1, self::EDITOR, ['author_assertions' => [$this->assertion()]]);
        self::assertNull($next['audit']['author_confirmation']);
        self::assertNull($next['audit']['review']);
        self::assertNull($next['preview']);
        self::assertSame($document['source_binding_sha256'], $next['source_binding_sha256']);
    }

    public function test_a_stale_expected_revision_is_rejected_without_mutating_the_candidate(): void
    {
        $document = $this->fixture('draft-partial');
        $this->assertRejected(fn () => (new AttendanceReportDrafts)->revise($document, 1, self::EDITOR, ['author_assertions' => []]), 'stale_revision');
        self::assertSame(2, $document['document']['revision']);
    }

    public static function forbiddenEdits(): array
    {
        return [['counts'], ['sources'], ['metric'], ['scope'], ['template'], ['audit'], ['school_approval'], ['files_export']];
    }

    #[DataProvider('forbiddenEdits')]
    public function test_a_user_edit_cannot_patch_source_facts_scope_or_decisions(string $field): void
    {
        $document = $this->fixture('draft-partial');
        $this->assertRejected(fn () => (new AttendanceReportDrafts)->revise($document, 2, self::EDITOR, [$field => $document[$field]]), 'author_assertions_only');
    }

    public function test_correction_resolution_and_actor_attribution_cannot_be_forged_by_an_edit(): void
    {
        $drafts = new AttendanceReportDrafts;
        $document = $this->fixture('draft-missing');
        $assertion = $this->assertion();
        $assertion['actor_id'] = $document['audit']['author_id'];
        $this->assertRejected(fn () => $drafts->revise($document, 1, self::EDITOR, ['author_assertions' => [$assertion]]), 'assertion_attribution_or_resolution');
        $assertion = $this->assertion();
        $assertion['resolution'] = 'owner_corrected';
        $this->assertRejected(fn () => $drafts->revise($document, 1, self::EDITOR, ['author_assertions' => [$assertion]]), 'assertion_attribution_or_resolution');
    }

    public static function invalidInputs(): array
    {
        $reasons = [
            'negative_count' => 'schema.', 'float_count' => 'invalid_native_value', 'integral_float' => 'invalid_native_value',
            'nested_object' => 'invalid_native_value', 'bool_count' => 'schema.',
            'unknown_field' => 'schema.', 'bad_date' => 'schema.', 'same_day_term' => 'term_date_order',
            'inverted_term' => 'term_date_order', 'calendar_quarter' => 'schema.',
            'wrong_audience_school' => 'school_mismatch', 'bad_timezone' => 'iana_timezone_required',
            'foreign_returned_scope' => 'scope_mismatch', 'unbound_available' => 'unbound_available_source',
            'promoted_complete' => 'schema.', 'wrong_percent' => 'metric_mismatch',
            'source_hash_tamper' => 'source_binding_mismatch', 'content_hash_tamper' => 'content_hash_mismatch',
            'template_tamper' => 'schema.', 'preview_actor_tamper' => 'preview_binding_or_expiry_mismatch',
            'preview_expiry_tamper' => 'preview_binding_or_expiry_mismatch', 'missing_predecessor' => 'invalid_revision_predecessor',
        ];

        return array_map(static fn (string $case, string $reason): array => [$case, $reason], array_keys($reasons), array_values($reasons));
    }

    #[DataProvider('invalidInputs')]
    public function test_rejects_malformed_incoherent_or_tampered_inputs_for_the_expected_reason(string $case, string $reason): void
    {
        $document = $this->fixture($case === 'preview_actor_tamper' || $case === 'preview_expiry_tamper' ? 'preview-blocked' : 'draft-partial');
        match ($case) {
            'negative_count' => $document['counts']['absent'] = -1,
            'float_count' => $document['counts']['present'] = 80.5,
            'integral_float' => $document['counts']['present'] = 80.0,
            'nested_object' => $document['scope']['audience'] = (object) $document['scope']['audience'],
            'bool_count' => $document['counts']['present'] = true,
            'unknown_field' => $document['counts']['unknown'] = 1,
            'bad_date' => $document['scope']['starts_on'] = '2026-02-30',
            'same_day_term' => $document['scope']['starts_on'] = $document['scope']['ends_on'],
            'inverted_term' => $document['scope']['starts_on'] = '2026-12-01',
            'calendar_quarter' => $document['scope']['period_kind'] = 'calendar_quarter',
            'wrong_audience_school' => $document['scope']['audience']['school_id'] = self::EDITOR,
            'bad_timezone' => $document['scope']['timezone'] = 'server-default',
            'foreign_returned_scope' => $document['sources']['attendance']['returned_scope'] = [...array_intersect_key($document['scope'], array_flip(['school_id', 'class_id', 'academic_year_id', 'term_id'])), 'class_id' => self::EDITOR],
            'unbound_available' => $document['sources']['attendance']['availability'] = 'available',
            'promoted_complete' => $document['sources']['attendance']['completeness'] = 'complete',
            'wrong_percent' => $document['metric']['percent'] = '90.00',
            'source_hash_tamper' => $document['sources']['attendance']['source_revision'] = 'untrusted-forged-source-claim',
            'content_hash_tamper' => $document['author_assertions'][0]['text'] = 'Изменённый текст',
            'template_tamper' => $document['template']['version'] = 2,
            'preview_actor_tamper' => $document['preview']['actor_id'] = self::EDITOR,
            'preview_expiry_tamper' => $document['preview']['expires_at'] = $document['preview']['issued_at'],
            'missing_predecessor' => $document['document']['predecessor_sha256'] = null,
        };
        $this->assertRejected(fn () => (new AttendanceReportDrafts)->preview($document, $this->now()), $reason);
    }

    public static function semanticExamples(): array
    {
        $cases = json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/AttendanceReports/semantic-cases.json'), true, flags: JSON_THROW_ON_ERROR)['cases'];

        return array_combine(array_column($cases, 'id'), array_map(static fn (array $case): array => [$case], $cases));
    }

    #[DataProvider('semanticExamples')]
    public function test_checks_resealed_semantic_cases_independently_of_hash_tamper(array $case): void
    {
        $drafts = new AttendanceReportDrafts;
        if ($case['reason'] !== null) {
            $this->assertRejected(fn () => $drafts->preview($case['document'], $this->now()), $case['reason']);
        } else {
            $preview = $drafts->preview($case['document'], $this->now());
            self::assertFalse($preview->confirmable);
            self::assertContains($case['blocker'], $preview->blockers);
        }
    }

    public function test_rejects_recursive_native_arrays_without_unbounded_traversal(): void
    {
        $document = $this->fixture('draft-missing');
        $document['recursive'] = &$document;
        $this->assertRejected(fn () => (new AttendanceReportDrafts)->preview($document, $this->now()), 'invalid_native_value');
    }

    public function test_invalid_data_errors_do_not_include_source_values_or_narrative(): void
    {
        $document = $this->fixture('draft-partial');
        $secret = 'private-transcript-value-should-never-appear-in-errors';
        $document['scope']['timezone'] = $secret;
        try {
            (new AttendanceReportDrafts)->preview($document, $this->now());
            self::fail('Invalid timezone accepted.');
        } catch (InvalidAttendanceReport $error) {
            self::assertStringNotContainsString($secret, $error->getMessage().json_encode($error->violations));
            self::assertNotEmpty($error->violations);
        }
    }

    public function test_term_end_is_checked_in_the_school_timezone_at_the_exact_midnight(): void
    {
        $document = $this->fixture('draft-missing');
        $drafts = new AttendanceReportDrafts;
        self::assertContains('term_not_ended', $drafts->preview($document, new DateTimeImmutable('2026-10-30T19:59:59Z'))->blockers);
        self::assertNotContains('term_not_ended', $drafts->preview($document, new DateTimeImmutable('2026-10-30T20:00:00Z'))->blockers);
    }

    private function assertRejected(callable $operation, ?string $reason = null): void
    {
        try {
            $operation();
            self::fail('Invalid draft accepted.');
        } catch (InvalidAttendanceReport $error) {
            self::assertNotEmpty($error->violations);
            if ($reason !== null) {
                if (str_ends_with($reason, '.')) {
                    self::assertNotEmpty(array_filter($error->violations, static fn (array $v): bool => str_starts_with($v['reason'], $reason)));
                } else {
                    self::assertContains($reason, array_column($error->violations, 'reason'));
                }
            }
        }
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/AttendanceReports/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertion(): array
    {
        return ['id' => '019a0000-0000-7000-8000-000000000088', 'kind' => 'correction_request', 'actor_id' => self::EDITOR, 'at' => '2026-11-05T12:10:00Z', 'text' => 'Автор оспаривает count; Journal не исправлен.', 'disputed_field' => 'counts.absent', 'source_ref' => 'attendance', 'resolution' => 'unresolved'];
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-05T13:00:00Z');
    }
}
