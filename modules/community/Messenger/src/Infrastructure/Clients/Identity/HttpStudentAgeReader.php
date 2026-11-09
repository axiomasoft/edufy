<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Identity;

use Messenger\Application\Ports\Identity\AgeBand;
use Messenger\Application\Ports\Identity\StudentAgeReader;

/** Age band over identity.principal.resolve (no birth date crosses the wire); an absent band is Unknown. */
final readonly class HttpStudentAgeReader implements StudentAgeReader
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function ageBand(string $userId): AgeBand
    {
        $band = $this->principals->one($userId, 'student_age_reader.age_band')['age']['band'];

        return is_string($band) ? (AgeBand::tryFrom($band) ?? AgeBand::Unknown) : AgeBand::Unknown;
    }
}
