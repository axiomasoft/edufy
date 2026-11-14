<?php

declare(strict_types=1);

namespace Government\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Domain\Ministry\Services\SchoolJurisdictionService;
use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Support\Str;

/**
 * Government reference answers over its own tables only (no school provider, no PII, no JOIN with school data).
 * territories.read resolves an active country/region pair by code; jurisdictions.read returns the current authority
 * and its revision from Government history (the authority source; the school projection is never consulted).
 */
final readonly class ReferenceWireHandlers
{
    public function __construct(private TenantContext $tenant, private SchoolJurisdictionService $jurisdictions) {}

    public function territory(OperationRequest $request): HandlerResult
    {
        $this->assertPlatform($request);

        return $this->tenant->runFor(TenantKey::platform(), fn (): HandlerResult => $this->pair($request));
    }

    private function pair(OperationRequest $request): HandlerResult
    {
        $country = Country::query()->where('code', (string) $request->payload['country_code'])->where('is_active', true)->first(['id', 'code']);
        $region = $country === null ? null : Region::query()->where('country_id', $country->id)
            ->where('code', (string) $request->payload['region_code'])->where('is_active', true)->first(['id', 'code']);

        return new HandlerResult(['result' => $region === null || $country === null ? null : [
            'country_id' => $country->id, 'region_id' => $region->id, 'country_code' => $country->code, 'region_code' => $region->code,
        ]]);
    }

    public function jurisdiction(OperationRequest $request): HandlerResult
    {
        $school = (string) $request->payload['school_id'];
        if ($request->scope['owner'] !== 'government' || $request->scope['type'] !== 'school' || $request->scope['id'] !== $school || ! Str::isUuid($school)) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'government.school_scope_mismatch']]);
        }

        return $this->tenant->runFor(new TenantKey('school', $school), fn (): HandlerResult => new HandlerResult(['result' => [
            'authority_id' => $this->currentAuthority($school),
            'revision' => $this->jurisdictions->revision($school),
        ]]));
    }

    private function currentAuthority(string $school): ?string
    {
        $date = today()->toDateString();
        // A scheduled transfer closes the old interval in the future. Keep it current until [valid_from, valid_to) ends.
        $history = SchoolMinistryHistory::query()->where('school_id', $school)
            ->where('valid_from', '<=', $date)->orderByDesc('valid_from')->get(['ministry_id', 'valid_to']);
        foreach ($history as $row) {
            if ($row->valid_to === null || $row->valid_to->toDateString() > $date) {
                return $row->ministry_id;
            }
        }

        return null;
    }

    private function assertPlatform(OperationRequest $request): void
    {
        if ($request->scope['owner'] !== 'government' || $request->scope['type'] !== 'platform' || $request->scope['id'] !== null) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'government.platform_scope_required']]);
        }
    }
}
