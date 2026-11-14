<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Principals;

use Edufy\Runtime\Auth\PrincipalDirectory;
use Identity\Application\Principals\ValidateActorCredential;
use SensitiveParameter;

/** In-process validate. No successful result is cached. */
final readonly class LocalPrincipalDirectory implements PrincipalDirectory
{
    public function __construct(private ValidateActorCredential $validate) {}

    public function validate(#[SensitiveParameter] string $actorCredential, string $audience): ?array
    {
        $result = $this->validate->execute($actorCredential, $audience);
        if ($result === null) {
            return null;
        }

        return $result + ['audience' => $audience];
    }
}
