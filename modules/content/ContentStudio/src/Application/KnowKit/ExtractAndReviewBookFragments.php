<?php

declare(strict_types=1);

namespace ContentStudio\Application\KnowKit;

use ContentStudio\Contracts\KnowKit\KnowKitBookExtractionPort;
use ContentStudio\Contracts\KnowKit\KnowKitCorpusReleaseReceipt;
use ContentStudio\Contracts\KnowKit\KnowKitExtractionFragment;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ExtractAndReviewBookFragments
{
    /** @var list<string> */
    public const array UNQUALIFIED_PARSERS = [
        'docling:unqualified',
        'mineru:unqualified',
        'pymupdf:agpl_unqualified',
    ];

    public function __construct(
        private KnowKitBookExtractionPort $port,
    ) {}

    /**
     * @param  array<string, mixed>  $command
     * @return list<KnowKitExtractionFragment>
     */
    public function extractAndReview(array $command): array
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('KnowKit book extraction must not run inside an active SQL transaction.');
        }

        if (($command['source_legal_status'] ?? '') !== 'approved' || ($command['rights_status'] ?? '') !== 'active') {
            throw new DomainException('Book extraction requires an approved KbSource and active rights revision.');
        }

        $allowedActions = (array) ($command['allowed_actions'] ?? []);
        if (! in_array('ocr.extraction', $allowedActions, true)) {
            throw new DomainException('Active rights revision does not grant ocr.extraction permission.');
        }

        $parserProfile = trim((string) ($command['parser_profile'] ?? ''));
        if ($parserProfile === '' || in_array($parserProfile, self::UNQUALIFIED_PARSERS, true)) {
            throw new DomainException("Parser profile [{$parserProfile}] is blocked or unqualified per third-party policy.");
        }

        foreach (['parser_version', 'ocr_version', 'schema_version', 'original_sha256'] as $required) {
            if (trim((string) ($command[$required] ?? '')) === '') {
                throw new InvalidArgumentException("Book extraction requires pinned [{$required}].");
            }
        }

        return $this->port->extractAndReviewBook($command);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    public function releaseReviewedCorpus(array $command): KnowKitCorpusReleaseReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('KnowKit corpus release must not run inside an active SQL transaction.');
        }

        /** @var list<KnowKitExtractionFragment> $fragments */
        $fragments = $command['fragments'] ?? [];
        if ($fragments === []) {
            throw new InvalidArgumentException('Corpus release requires at least one reviewed fragment.');
        }

        foreach ($fragments as $fragment) {
            if (! $fragment instanceof KnowKitExtractionFragment) {
                throw new InvalidArgumentException('All corpus release fragments must be KnowKitExtractionFragment instances.');
            }
            if (! $fragment->isEligibleForStudentRelease()) {
                throw new DomainException("Fragment [{$fragment->fragmentId}] failed subject review or contains answer-key/formula-loss/injection contamination.");
            }
        }

        return $this->port->releaseCorpus($command);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    public function invalidateOnRevokeOrCorrection(array $command): KnowKitCorpusReleaseReceipt
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('KnowKit corpus invalidation must not run inside an active SQL transaction.');
        }

        $reason = trim((string) ($command['reason'] ?? ''));
        if (! in_array($reason, ['rights_revoked', 'source_corrected', 'source_withdrawn'], true)) {
            throw new InvalidArgumentException("Unsupported corpus invalidation reason [{$reason}].");
        }

        return $this->port->invalidateCorpus($command);
    }
}
