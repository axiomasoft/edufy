<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Local consumer copy of Social/Contracts/PrivacyDescriptor (owner: community); disposition pending:C5.2 (A2.5). */
final readonly class PrivacyDescriptor
{
    /**
     * @param  list<string>  $allowedScopes
     * @param  list<string>  $contourLevels
     */
    public function __construct(
        public SocialScope $scope,
        public array $allowedScopes,
        public SocialScope $defaultScope,
        public SocialScope $maxScope,
        public SocialScope $minorMaxScope,
        public SocialScope $minorDefaultScope,
        public array $contourLevels,
        public ?string $contourLevel = null,
        public ?string $groupId = null,
    ) {}

    /** @return array<string, mixed> */
    public function toContractArray(): array
    {
        $payload = [
            'scope' => $this->scope->value,
            'allowed_scopes' => $this->allowedScopes,
            'default_scope' => $this->defaultScope->value,
            'max_scope' => $this->maxScope->value,
            'minor_max_scope' => $this->minorMaxScope->value,
            'minor_default_scope' => $this->minorDefaultScope->value,
            'contour_levels' => $this->contourLevels,
        ];

        if ($this->contourLevel !== null) {
            $payload['contour_level'] = $this->contourLevel;
        }

        if ($this->groupId !== null) {
            $payload['group_id'] = $this->groupId;
        }

        return $payload;
    }
}
