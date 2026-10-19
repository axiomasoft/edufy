<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface MarkWriter
{
    public function record(MarkInput $input, string $actorId): MarkData;

    public function correct(string $markId, string $value, string $actorId, ?string $comment = null): MarkData;

    /**
     * @param  list<string>  $rootIds
     * @return array<string, MarkData>
     */
    public function effective(array $rootIds): array;

    public function recordAiConfirmed(MarkInput $input, string $actorId, string $aiTaskId): MarkData;
}
