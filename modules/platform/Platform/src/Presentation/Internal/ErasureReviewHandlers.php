<?php

declare(strict_types=1);

namespace Platform\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Platform\Contracts\ErasureReviewSource;

/** Current subject review facts for the existing AI privacy boundary; no erasure/cleanup authorization. */
final readonly class ErasureReviewHandlers
{
    public function __construct(private TenantContext $tenant, private ErasureReviewSource $reviews) {}

    public function requests(OperationRequest $request): HandlerResult
    {
        $scope = $request->scope;
        $student = $request->payload['student_id'] ?? null;
        if ($request->caller->service !== 'ai' || $scope['owner'] !== 'platform'
            || $scope['purpose'] !== 'erasure_review_source.requests' || ! in_array($scope['type'], ['platform', 'school'], true)
            || ($scope['type'] === 'platform' ? $scope['id'] !== null : ! is_string($scope['id']))
            || ! is_string($student) || ! Str::isUuid($student)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $key = $scope['type'] === 'platform' ? TenantKey::platform() : new TenantKey('school', $scope['id']);

        return $this->tenant->runFor($key, function () use ($student): HandlerResult {
            $rows = $this->reviews->requests($student);
            if (count($rows) > 1000) {
                throw new WireException(ErrorCode::Unavailable);
            }

            return new HandlerResult(['result' => $rows]);
        });
    }
}
