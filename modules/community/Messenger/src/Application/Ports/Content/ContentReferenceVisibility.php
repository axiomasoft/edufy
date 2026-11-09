<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Content;

interface ContentReferenceVisibility
{
    /** Current owning grants/revisions; requested refs are hints, never authority.
     * @param list<string> $references
     * @return array<string,array{visible:bool,revision:int,section_hash:?string,passage:?string}> */
    public function read(string $accountId, array $references, string $purpose = 'transcript.display'): array;
}
