<?php

declare(strict_types=1);

namespace Analytics\Tests\Support;

use Analytics\Application\Ports\Identity\ParentRelationshipReader;
use SchoolOrg\Tests\Support\ParentLinkReads;

/** C1.1: scripted Identity parent_relationship_reader owner for Analytics tests (see SchoolOrg\Tests\Support\ParentLinks). */
final class ScriptedParentRelationships implements ParentRelationshipReader
{
    use ParentLinkReads;
}
