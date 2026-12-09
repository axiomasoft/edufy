<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Vaulter\ValueObjects\Access\Actor;

final readonly class IssueCommerceAssetReadGrant
{
    public function __construct(private IssueDocumentReadGrant $grants) {}

    public function execute(array $payload, string $environment, Actor $actor, string $caller, string $correlation): array
    {
        if ($caller !== 'commerce') {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->grants->execute($payload, $environment, $actor, $caller, $correlation, commerceAsset: true);
    }
}
