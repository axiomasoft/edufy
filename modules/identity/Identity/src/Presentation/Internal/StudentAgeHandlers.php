<?php

declare(strict_types=1);

namespace Identity\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Identity\Contracts\StudentAgeReader;
use Illuminate\Support\Str;

/** C3.1: identity.student_age_reader.* over the identity-owned StudentAgeReader (age facts only, no birth date). */
final readonly class StudentAgeHandlers
{
    public function __construct(private StudentAgeReader $ages) {}

    public function isMinor(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->ages->isMinor(self::id($request, 'student_id'))]);
    }

    public function ageBand(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->ages->ageBand(self::id($request, 'user_id'))->value]);
    }

    public function ageYears(OperationRequest $request): HandlerResult
    {
        return new HandlerResult(['result' => $this->ages->ageYears(self::id($request, 'user_id'))]);
    }

    private static function id(OperationRequest $request, string $key): string
    {
        $id = $request->payload[$key] ?? null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/'.$key, 'reason' => 'identity.uuid_required']]);
        }

        return $id;
    }
}
