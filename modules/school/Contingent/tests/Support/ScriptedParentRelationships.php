<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Application\Ports\Identity\ParentRelationshipReader;
use SchoolOrg\Tests\Support\ParentLinkReads;

/** C1.1: scripted Identity parent_relationship_reader owner for Contingent tests (see SchoolOrg\Tests\Support\ParentLinks). */
final class ScriptedParentRelationships implements ParentRelationshipReader
{
    use ParentLinkReads;
}
