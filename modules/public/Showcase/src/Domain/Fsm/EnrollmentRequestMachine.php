<?php

declare(strict_types=1);

namespace Showcase\Domain\Fsm;

use App\Runtime\CompositionManifest;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;
use Showcase\Application\ShowcaseWriter;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Fsm\Guards\EnrollmentRequestGuard;
use Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy;

final readonly class EnrollmentRequestMachine
{
    public function requestCreation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'enrollment.request',
            from: '[*]',
            to: EnrollmentRequestStatus::New->value,
            guard: $this->guardRequestCreation(...),
            policy: $this->policyRequestCreation(...),
            action: $this->actionRequestCreation(...),
        );
    }

    public function registerCreation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'enrollment.register',
            from: '[*]',
            to: EnrollmentRequestStatus::New->value,
            guard: $this->guardRegisterCreation(...),
            policy: $this->policyRegisterCreation(...),
            action: $this->actionRegisterCreation(...),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(
                name: 'enrollment.take_in_review',
                from: [EnrollmentRequestStatus::New->value],
                to: EnrollmentRequestStatus::Contacted->value,
                guard: $this->guardTakeInReview(...),
                policy: $this->policyStaff(...),
                action: $this->actionTakeInReview(...),
            ),
            new NamedTransition(
                name: 'enrollment.supplement_child_grade',
                from: [EnrollmentRequestStatus::Contacted->value],
                to: EnrollmentRequestStatus::Contacted->value,
                guard: $this->guardSupplementChildGrade(...),
                policy: $this->policyStaff(...),
                action: $this->actionSupplementChildGrade(...),
            ),
            new NamedTransition(
                name: 'enrollment.approve',
                from: [EnrollmentRequestStatus::Contacted->value],
                to: EnrollmentRequestStatus::Approved->value,
                guard: $this->guardApprove(...),
                policy: $this->policyStaff(...),
                action: $this->actionApprove(...),
            ),
            new NamedTransition(
                name: 'enrollment.reject',
                from: [EnrollmentRequestStatus::New->value, EnrollmentRequestStatus::Contacted->value],
                to: EnrollmentRequestStatus::Rejected->value,
                guard: $this->guardInvokedByShowcaseWriter(...),
                policy: $this->policyStaff(...),
                action: $this->actionReject(...),
            ),
            new NamedTransition(
                name: 'enrollment.cancel',
                from: [
                    EnrollmentRequestStatus::New->value,
                    EnrollmentRequestStatus::Contacted->value,
                    EnrollmentRequestStatus::Approved->value,
                ],
                to: EnrollmentRequestStatus::Cancelled->value,
                guard: $this->guardInvokedByShowcaseWriter(...),
                policy: $this->policyCancel(...),
                action: $this->actionCancel(...),
            ),
        ];
    }

    private function guardInvokedByShowcaseWriter(): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestGuard::class)->invokedByShowcaseWriter();
    }

    /** @param array<string, mixed> $payload */
    private function guardRequestCreation(array $payload): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestGuard::class)->invokedByShowcaseWriter()
            && app(EnrollmentRequestGuard::class)->request($payload);
    }

    /** @param array<string, mixed> $payload */
    private function policyRequestCreation(?string $actorId, array $payload): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestPolicy::class)->submit($actorId, $payload);
    }

    /** @param array<string, mixed> $payload */
    private function actionRequestCreation(array $payload, ?string $actorId): string
    {
        $this->requireExecutionAdmission();

        return app(ShowcaseWriter::class)->requestAction(payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    private function guardRegisterCreation(array $payload): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestGuard::class)->invokedByShowcaseWriter()
            && app(EnrollmentRequestGuard::class)->register($payload);
    }

    /** @param array<string, mixed> $payload */
    private function policyRegisterCreation(?string $actorId, array $payload): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestPolicy::class)->register($actorId, $payload);
    }

    /** @param array<string, mixed> $payload */
    private function actionRegisterCreation(array $payload, ?string $actorId): string
    {
        $this->requireExecutionAdmission();

        return app(ShowcaseWriter::class)->registerAction(payload: $payload, actorId: $actorId);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardTakeInReview(array $subject, array $payload): bool
    {
        $this->requireExecutionAdmission();

        unset($subject);

        return app(EnrollmentRequestGuard::class)->invokedByShowcaseWriter()
            && app(EnrollmentRequestGuard::class)->optionalChildGradeOnReview($payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardSupplementChildGrade(array $subject, array $payload): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestGuard::class)->invokedByShowcaseWriter()
            && app(EnrollmentRequestGuard::class)->supplementChildGrade($subject, $payload);
    }

    /** @param array<string, mixed> $subject */
    private function guardApprove(array $subject): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestGuard::class)->invokedByShowcaseWriter()
            && app(EnrollmentRequestGuard::class)->approve($subject);
    }

    /** @param array<string, mixed> $subject */
    private function policyStaff(?string $actorId, array $subject): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestPolicy::class)->staff($actorId, $subject);
    }

    /** @param array<string, mixed> $subject */
    private function policyCancel(?string $actorId, array $subject): bool
    {
        $this->requireExecutionAdmission();

        return app(EnrollmentRequestPolicy::class)->cancel($actorId, $subject);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionTakeInReview(array $subject, array $payload): null
    {
        $this->requireExecutionAdmission();

        app(ShowcaseWriter::class)->transitionAction(kind: 'take_in_review', subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionSupplementChildGrade(array $subject, array $payload): null
    {
        $this->requireExecutionAdmission();

        app(ShowcaseWriter::class)->transitionAction(kind: 'supplement_child_grade', subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionApprove(array $subject, array $payload): null
    {
        $this->requireExecutionAdmission();

        app(ShowcaseWriter::class)->transitionAction(kind: 'approve', subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionReject(array $subject, array $payload): null
    {
        $this->requireExecutionAdmission();

        app(ShowcaseWriter::class)->transitionAction(kind: 'reject', subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionCancel(array $subject, array $payload): null
    {
        $this->requireExecutionAdmission();

        app(ShowcaseWriter::class)->transitionAction(kind: 'cancel', subject: $subject, payload: $payload);

        return null;
    }

    private function requireExecutionAdmission(): void
    {
        app(CompositionManifest::class)->requireCapability('public.showcase.state_machine_execution');
    }
}
