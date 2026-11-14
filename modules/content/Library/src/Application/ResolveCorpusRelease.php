<?php

declare(strict_types=1);

namespace Library\Application;

use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Library\Contracts\CorpusReleasePort;
use Library\Contracts\CorpusReleaseSnapshot;

final readonly class ResolveCorpusRelease
{
    public function __construct(
        private CorpusReleasePort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $command
     */
    public function publish(array $command): CorpusReleaseSnapshot
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Library corpus release publish must not run inside an active SQL transaction.');
        }

        if (($command['subject_review_completed'] ?? false) !== true) {
            throw new DomainException('Library corpus release requires completed subject review of extracted fragments.');
        }

        $fragments = (array) ($command['fragments'] ?? []);
        if ($fragments === []) {
            throw new InvalidArgumentException('Corpus release requires at least one reviewed fragment.');
        }

        foreach ($fragments as $fragment) {
            if (! is_array($fragment) || ($fragment['review_status'] ?? '') !== 'approved') {
                throw new DomainException('Unreviewed, answer-key, formula-loss, or prompt-injection fragment cannot be sealed into a published Library corpus.');
            }
            foreach (['answer_key', 'formula_loss', 'prompt_injection'] as $flag) {
                // Optional flags are boolean: only an absent flag or explicit false is safe to publish.
                if (array_key_exists($flag, $fragment) && $fragment[$flag] !== false) {
                    throw new DomainException('Unreviewed, answer-key, formula-loss, or prompt-injection fragment cannot be sealed into a published Library corpus.');
                }
            }
        }

        return $this->port->publishReviewedCorpus($command);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    public function resolveFragment(array $query): ?array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Library corpus fragment resolution must not run inside an active SQL transaction.');
        }

        if (($query['educational_eligibility_verified'] ?? false) !== true) {
            throw new DomainException('Educational eligibility (scope, age, current rights) must constrain retrieval before top-k.');
        }

        return $this->port->resolveReadableFragment($query);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    public function invalidate(array $command): CorpusReleaseSnapshot
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('Library corpus invalidation must not run inside an active SQL transaction.');
        }

        return $this->port->invalidateCorpusRelease($command);
    }
}
