<?php

declare(strict_types=1);

namespace AiCore\Application\Profile;

use AiCore\Contracts\PersonalArtifactLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** AI-local transaction/lock. Current Identity facts are checked by the protected operation; no remote callback. */
final readonly class SerializePersonalArtifacts implements PersonalArtifactLock
{
    public function synchronized(string $studentId, callable $operation): mixed
    {
        if (! Str::isUuid($studentId)) {
            throw new InvalidArgumentException('AI artifact subject must be a UUID.');
        }

        return DB::transaction(function () use ($studentId, $operation): mixed {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['ai-artifact:'.$studentId]);

            return $operation();
        });
    }
}
