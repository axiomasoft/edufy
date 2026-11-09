<?php

declare(strict_types=1);

use ContentStudio\Application\KnowKit\ExtractAndReviewBookFragments;
use ContentStudio\Infrastructure\Unavailable\Domain\UnavailableKnowKitBookExtraction;
use ContentStudio\Tests\Support\SyntheticP11ContentKnowKitWitnesses;
use DomainException;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed when KnowKit book extraction capability is unavailable', function (): void {
    $service = new ExtractAndReviewBookFragments(new UnavailableKnowKitBookExtraction);

    expect(fn () => $service->extractAndReview([
        'source_id' => '01950000-0000-7000-8000-000000003201',
        'source_legal_status' => 'approved',
        'rights_status' => 'active',
        'allowed_actions' => ['ocr.extraction'],
        'parser_profile' => 'knowkit-local-markdown:v1',
        'parser_version' => '0.1.0',
        'ocr_version' => 'ocr-none',
        'schema_version' => 'ir-v1',
        'file_version_id' => '01950000-0000-7000-8000-000000003202',
        'original_sha256' => str_repeat('a', 64),
    ]))->toThrow(CapabilityUnavailable::class, 'qualified_extraction_capability_unavailable');
});

it('extracts authorized book with provenance hashes, blocks unqualified third-party parsers, and withholds contaminated fragments', function (): void {
    $witness = new SyntheticP11ContentKnowKitWitnesses;
    $service = new ExtractAndReviewBookFragments($witness);

    foreach (ExtractAndReviewBookFragments::UNQUALIFIED_PARSERS as $blockedProfile) {
        expect(fn () => $service->extractAndReview([
            'source_id' => '01950000-0000-7000-8000-000000003210',
            'source_legal_status' => 'approved',
            'rights_status' => 'active',
            'allowed_actions' => ['ocr.extraction'],
            'parser_profile' => $blockedProfile,
            'parser_version' => '0.1.0',
            'ocr_version' => 'ocr-1',
            'schema_version' => 'ir-v1',
            'file_version_id' => '01950000-0000-7000-8000-000000003211',
            'original_sha256' => str_repeat('a', 64),
        ]))->toThrow(DomainException::class, 'is blocked or unqualified per third-party policy');
    }

    $fragments = $service->extractAndReview([
        'source_id' => '01950000-0000-7000-8000-000000003210',
        'source_legal_status' => 'approved',
        'rights_status' => 'active',
        'allowed_actions' => ['ocr.extraction'],
        'parser_profile' => 'knowkit-local-text:v1',
        'parser_version' => '0.1.0',
        'ocr_version' => 'ocr-v1',
        'schema_version' => 'ir-v1',
        'file_version_id' => '01950000-0000-7000-8000-000000003211',
        'original_sha256' => str_repeat('a', 64),
        'raw_sections' => [
            [
                'section_index' => 0,
                'chapter_title' => 'Глава 1',
                'page_span' => '5-7',
                'text' => 'Теорема Пифагора: в прямоугольном треугольнике квадрат длины гипотенузы равен сумме квадратов длин катетов.',
                'answer_key' => false,
                'formula_loss' => false,
                'prompt_injection' => false,
            ],
            [
                'section_index' => 1,
                'chapter_title' => 'Ответы к главе 1',
                'page_span' => '210-212',
                'text' => 'Ответы: 1) x=5; 2) y=12.',
                'answer_key' => true,
                'formula_loss' => false,
                'prompt_injection' => false,
            ],
        ],
    ]);

    expect($fragments)->toHaveCount(2)
        ->and($fragments[0]->isEligibleForStudentRelease())->toBeTrue()
        ->and($fragments[0]->textSha256)->toStartWith('sha-256:')
        ->and($fragments[1]->isEligibleForStudentRelease())->toBeFalse()
        ->and($fragments[1]->reviewStatus)->toBe('needs_review');

    expect(fn () => $service->releaseReviewedCorpus([
        'source_id' => '01950000-0000-7000-8000-000000003210',
        'original_id' => '01950000-0000-7000-8000-000000003212',
        'original_sha256' => str_repeat('a', 64),
        'fragments' => $fragments,
    ]))->toThrow(DomainException::class, 'failed subject review or contains answer-key');
});
