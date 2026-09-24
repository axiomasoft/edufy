<?php

declare(strict_types=1);
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\CrisisSourceType;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use Analytics\Application\Daily\IncrementalWindow;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Billing\Application\Gate\ReleaseReservation;
use Billing\Application\Gate\ReserveCredits;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Webhooks\WebhookProcessingObserver;
use Billing\Domain\Models\Payment;
use Billing\Infrastructure\Gate\SlotReservationRepository;
use Billing\Infrastructure\Metrics\BillingMetrics;
use Contingent\Contracts\TransferNotifier;
use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Application\Users\UserRecordWriter;
use Identity\Domain\Enums\ConsentType;
use Identity\Domain\Models\User;
use Moderation\Application\Prescreen\HeldWithoutCase;
use Moderation\Application\Reports\HeldMessageReportWriter;
use Moderation\Domain\Models\Report;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;
use Platform\Domain\Models\BelongsToRelatedSchool;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Domain\Models\ModelSnapshot;
use Platform\Domain\Models\RelatedSchoolRecord;
use Platform\Infrastructure\Lifecycle\Concerns\PurgesRowsByRetentionDays;
use Platform\Infrastructure\Lifecycle\ErasureSchoolQuery;
use Platform\Infrastructure\Lifecycle\TombstoneRetentionRunner;
use Platform\Infrastructure\StateMachine\HasStateMachine;
use Platform\Infrastructure\StateMachine\NamedStateMachine;
use Platform\Infrastructure\StateMachine\StateMachineRegistry;
use Platform\Support\ResolvedSetting;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;

return [
    'reverse_contracts' => [
        'Notifications' => [
            TransferNotifier::class,
        ],
    ],
    'shared_internal' => [
        BelongsToRelatedSchool::class,
        BelongsToSchool::class,
        DomainEventOutbox::class,
        ModelSnapshot::class,
        RelatedSchoolRecord::class,
        PurgesRowsByRetentionDays::class,
        ErasureSchoolQuery::class,
        TombstoneRetentionRunner::class,
        HasStateMachine::class,
        NamedStateMachine::class,
        StateMachineRegistry::class,
        ResolvedSetting::class,
    ],
    'legacy_internal' => [
        'AiCore' => [
            ReleaseReservation::class,
            ReserveCredits::class,
            SlotReservationRepository::class,
            BillingMetrics::class,
        ],
        'Billing' => [
            School::class,
        ],
        'ContentStudio' => [
            AgentCode::class,
            AiAgent::class,
            AiTask::class,
            AiTaskPayload::class,
            ReserveCredits::class,
            UserRecordWriter::class,
            HeldWithoutCase::class,
            School::class,
            SchoolClass::class,
        ],
        'Contingent' => [
            ClassGroup::class,
            ClassGroupMember::class,
            ClassSubject::class,
            SchoolClass::class,
        ],
        'Government' => [
            IncrementalWindow::class,
            SchoolAnalyticsDaily::class,
            EnrollmentEntryBasis::class,
            EnrollmentExitBasis::class,
            SchoolEnrollment::class,
            SchoolStaff::class,
            StudentEnrollment::class,
            User::class,
            AcademicYear::class,
            SchoolClass::class,
        ],
        'Marketplace' => [
            RegisterPayment::class,
            WebhookProcessingObserver::class,
            Payment::class,
            UserRecordWriter::class,
            ConsentType::class,
            User::class,
            Report::class,
            ActiveTeachingSanctionLookup::class,
        ],
        'Messenger' => [
            User::class,
            HeldMessageReportWriter::class,
        ],
        'Moderation' => [
            AgentCode::class,
            CrisisSourceType::class,
            SchoolStaff::class,
            User::class,
        ],
        'Showcase' => [
            PostMetaKind::class,
            PostMeta::class,
        ],
        'Social' => [
            SchoolEnrollment::class,
            SchoolStaff::class,
            StudentEnrollment::class,
            User::class,
            ClassSubject::class,
            SchoolClass::class,
        ],
        'Timetable' => [
            ClassSubject::class,
            School::class,
        ],
    ],
];
