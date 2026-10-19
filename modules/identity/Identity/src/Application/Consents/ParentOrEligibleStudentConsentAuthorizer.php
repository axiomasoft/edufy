<?php

declare(strict_types=1);

namespace Identity\Application\Consents;

use Identity\Contracts\ConsentRequest;
use Identity\Contracts\ConsentWriteAuthorizer;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;

final class ParentOrEligibleStudentConsentAuthorizer implements ConsentWriteAuthorizer
{
    public function authorize(ConsentRequest $request): void
    {
        if ($request->actorId === $request->studentId) {
            $this->authorizeStudent(request: $request);

            return;
        }

        if (ParentLink::query()
            ->where(column: 'parent_id', operator: '=', value: $request->actorId)
            ->where(column: 'student_id', operator: '=', value: $request->studentId)
            ->exists()) {
            return;
        }

        throw new ConsentAuthorizationException('consent-writer-is-not-legal-representative');
    }

    private function authorizeStudent(ConsentRequest $request): void
    {
        if ($request->selfConsentAge === null) {
            throw new ConsentAuthorizationException('consent-self-threshold-unavailable');
        }

        if ($request->selfConsentAge < 0) {
            throw new ConsentAuthorizationException('consent-self-threshold-invalid');
        }

        $birthDate = User::query()->findOrFail($request->studentId)->birth_date;

        if ($birthDate === null || $birthDate->age < $request->selfConsentAge) {
            throw new ConsentAuthorizationException('consent-self-writer-not-eligible');
        }
    }
}
