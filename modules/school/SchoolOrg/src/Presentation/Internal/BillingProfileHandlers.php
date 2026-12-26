<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use SchoolOrg\Contracts\SchoolWireScope;
use SchoolOrg\Domain\Models\School;

final readonly class BillingProfileHandlers
{
    public function __construct(private SchoolWireScope $scope) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $caller = $request->caller->service;
        $readers = config('school.wire.billing_profile_readers', ['commerce', 'ai', 'admin', 'platform']);
        if (! is_array($readers) || ! in_array($caller, $readers, true)
            || $request->scope['owner'] !== 'school' || $request->scope['purpose'] !== 'billing_profile.read') {
            throw new WireException(ErrorCode::Forbidden);
        }

        $schoolId = $request->payload['school_id'];
        if ($request->scope['type'] === 'platform') {
            if (! in_array($caller, ['admin', 'platform'], true) || $request->scope['id'] !== null) {
                throw new WireException(ErrorCode::Forbidden);
            }
        } else {
            $this->scope->assertSchool($request, $schoolId);
        }

        return $this->scope->run($request, function () use ($schoolId): HandlerResult {
            $school = School::query()->find($schoolId, [
                'id', 'billing_classification_status', 'ownership_kind', 'billing_mode',
                'billing_profile_revision', 'billing_profile_classified_at', 'is_active',
                'ministry_id', 'region_id', 'network_id',
            ]);
            if ($school === null) {
                throw new WireException(ErrorCode::NotFound);
            }

            return new HandlerResult(['result' => [
                'school_id' => $school->id,
                'billing_classification_status' => $school->billing_classification_status,
                'ownership_kind' => $school->ownership_kind?->value,
                'billing_mode' => $school->billing_mode?->value,
                'billing_profile_revision' => $school->billing_profile_revision,
                'billing_profile_classified_at' => $school->billing_profile_classified_at?->toISOString(),
                'is_active' => $school->is_active,
                'ministry_id' => $school->ministry_id,
                'region_id' => $school->region_id,
                'network_id' => $school->network_id,
            ]]);
        });
    }
}
