<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Contracts\PersonalArtifactLock;
use AiCore\Contracts\PersonalArtifactWriter;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** One observed current decision per local write, never a persisted or request-wide grant. */
final class AuthorizedPersonalArtifactWriter implements PersonalArtifactWriter
{
    /** @var array<string, true> Exact student/school operations currently executing under their local lock. */
    private array $active = [];

    public function __construct(private PersonalArtifactLock $lock, private ConsentRevocationHandler $consent, private TenantContext $tenant) {}

    public function write(string $studentId, ?string $schoolId, callable $operation): mixed
    {
        Str::isUuid($studentId) || throw new InvalidArgumentException('Personal artifact subject must be a UUID.');
        $this->tenant->key()->storedId(); // An unsupported or missing contour is never inferred as platform.
        if ($schoolId !== null) {
            TenantKey::assertColumn($this->tenant, $schoolId);
        }
        $key = $studentId.':'.($schoolId ?? 'platform');
        if (isset($this->active[$key])) {
            return $operation();
        }
        DB::transactionLevel() === 0 || throw new LogicException('Personal artifact authorization must start outside a local transaction.');
        $this->consent->assertProfileUpdatesAllowed(studentId: $studentId, schoolId: $schoolId);

        return $this->lock->synchronized($studentId, function () use ($key, $operation): mixed {
            $this->active[$key] = true;
            try {
                return $operation();
            } finally {
                unset($this->active[$key]);
            }
        });
    }
}
