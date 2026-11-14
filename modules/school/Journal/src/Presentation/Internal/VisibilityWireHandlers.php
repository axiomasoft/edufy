<?php

declare(strict_types=1);

namespace Journal\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Journal\Application\Ports\Identity\ParentRelationshipReader;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.visibility.check (consumer: files) — the authoritative answer whether an account may see a school object
 * (its attachments). Files resolves the account itself and sends account_id with the file's school as scope.
 * submission: visible to its student, a linked parent, the subject teacher or a school admin/director.
 * Any other object type, a missing object or an object of another school is not visible (fail closed).
 * revision = submission attempt.
 */
final readonly class VisibilityWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private JournalPolicy $policy, private ParentRelationshipReader $parents) {}

    public function check(OperationRequest $request): HandlerResult
    {
        if ($request->scope['type'] !== 'school') {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'school.school_scope_required']]);
        }
        $type = (string) $request->payload['object_type'];
        $id = (string) $request->payload['object_id'];
        $account = (string) $request->payload['account_id'];
        $schoolId = $request->scope['id'] ?? null;

        if (! is_string($schoolId) || $type !== 'submission') {
            return new HandlerResult(['result' => ['visible' => false, 'revision' => 0]]);
        }

        return $this->scope->run($request, function () use ($id, $account, $schoolId): HandlerResult {
            $submission = Submission::query()->whereKey($id)->where('school_id', $schoolId)->first();
            if (! $submission instanceof Submission || ! $this->sameSchool($submission->school_id, $schoolId)) {
                return new HandlerResult(['result' => ['visible' => false, 'revision' => 0]]);
            }

            return new HandlerResult(['result' => ['visible' => $this->maySee($submission, $account, $schoolId), 'revision' => (int) $submission->attempt]]);
        });
    }

    private function maySee(Submission $submission, string $account, string $schoolId): bool
    {
        if (! $this->sameSchool($submission->school_id, $schoolId)) {
            return false;
        }
        if ($submission->student_id === $account || $this->parents->linksParentToStudent($account, $submission->student_id)) {
            return true;
        }
        $assignment = Assignment::query()->whereKey($submission->assignment_id)->where('school_id', $schoolId)->first();
        $subjectId = $assignment?->getAttribute('class_subject_id');
        if (! $assignment instanceof Assignment || ! $this->sameSchool($assignment->school_id, $schoolId) || ! is_string($subjectId) || $subjectId === '') {
            return false;
        }
        try {
            $this->policy->write(actorId: $account, subjectId: $subjectId);

            return true;
        } catch (JournalException) {
            return false;
        }
    }

    private function sameSchool(mixed $stored, mixed $scopeSchool): bool
    {
        return is_string($stored) && is_string($scopeSchool) && strcasecmp($stored, $scopeSchool) === 0;
    }
}
