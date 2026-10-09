<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Local consumer copy of Social/Contracts/SocialPostRef (owner: community); disposition pending:C5.2 (A2.5). */
final readonly class SocialPostRef
{
    public function __construct(public string $ref) {}
}
