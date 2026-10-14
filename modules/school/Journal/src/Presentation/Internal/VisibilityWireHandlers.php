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
 * C1.2: school.visibility.check (consumer: files) — the authoritative answer whether an account may see a school object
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

        return $this->scope->run($request, function () use ($type, $id, $account): HandlerResult {
            $submission = $type === 'submission' ? Submission::query()->find($id) : null;
            if (! $submission instanceof Submission) {
                return new HandlerResult(['result' => ['visible' => false, 'revision' => 0]]);
            }

            return new HandlerResult(['result' => ['visible' => $this->maySee($submission, $account), 'revision' => (int) $submission->attempt]]);
        });
    }

    private function maySee(Submission $submission, string $account): bool
    {
        if ($submission->student_id === $account || $this->parents->linksParentToStudent($account, $submission->student_id)) {
            return true;
        }
        $subjectId = Assignment::query()->whereKey($submission->assignment_id)->value('class_subject_id');
        if (! is_string($subjectId)) {
            return false;
        }
        try {
            $this->policy->write(actorId: $account, subjectId: $subjectId);

            return true;
        } catch (JournalException) {
            return false;
        }
    }
}
