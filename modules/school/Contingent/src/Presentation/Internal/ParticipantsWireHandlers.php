<?php

declare(strict_types=1);

namespace Contingent\Presentation\Internal;

use Contingent\Contracts\SchoolParticipantsReader;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use SchoolOrg\Presentation\Internal\SchoolWireScope;

/**
 * school.participants.read (consumer: academy Clubs). Students with an active or academic-leave enrollment in the
 * school, keyset-paged by student id (100 per page; the cursor is the last id). School scope of the payload school.
 */
final readonly class ParticipantsWireHandlers
{
    public function __construct(private SchoolWireScope $scope, private SchoolParticipantsReader $participants) {}

    public function read(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->scope->assertSchool($request, $schoolId);
        $cursor = $request->payload['cursor'] ?? null;

        return $this->scope->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->participants->page($schoolId, is_string($cursor) ? $cursor : null)]));
    }
}
