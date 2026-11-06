<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Internal current metadata read. Does not admit a human/report operation or prove history. */
interface ClassTermContextReader
{
    /** Fresh coherent read; exact reuse rejects changed, unavailable or deleted dependencies. */
    public function read(ClassTermSelection $selection, ?string $expectedRevision = null): ClassTermContext;
}
