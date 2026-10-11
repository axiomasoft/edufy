<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Journal\Application\Ports\Identity\ParentRelationshipReader;
use SchoolOrg\Tests\Support\ParentLinkReads;

/** C1.1: scripted Identity parent_relationship_reader owner for Journal tests (see SchoolOrg\Tests\Support\ParentLinks). */
final class ScriptedParentRelationships implements ParentRelationshipReader
{
    use ParentLinkReads;
}
