<?php

declare(strict_types=1);

use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Domain\Knowledge\ValueObjects\ExtractionChecklist;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->gate = app(LegalPublicationGate::class);
    $this->creator = User::factory()->create();
    $this->topic = KbTopic::factory()->create();
});

it('blocks publication for protected textbook sources without approved legal status', function (KbSourceType $type): void {
    $source = KbSource::factory()->create([
        'source_type' => $type->value,
        'legal_status' => KbLegalStatus::LegalReviewPending->value,
        'created_by' => $this->creator->id,
    ]);
    $entry = KbEntry::factory()->create([
        'topic_id' => $this->topic->id,
        'source_id' => $source->id,
        'created_by' => $this->creator->id,
    ]);

    $verdict = $this->gate->isCleared($entry->load('source'));

    expect($verdict->cleared)->toBeFalse()
        ->and($verdict->reason)->toBe('legal_status_not_approved');
})->with([
    'soviet textbook' => KbSourceType::SovietTextbook,
    'modern textbook' => KbSourceType::ModernTextbook,
    'hybrid' => KbSourceType::Hybrid,
]);

it('clears extracted methodology and platform-compiled entries without legal verdict', function (): void {
    $methodologySource = KbSource::factory()->create([
        'source_type' => KbSourceType::ExtractedMethodology->value,
        'legal_status' => KbLegalStatus::Unreviewed->value,
        'extraction_method' => (new ExtractionChecklist(
            ownWords: true,
            ownExamples: true,
            ownTypology: true,
            multiSourceSynthesis: true,
            noSourceStructureReproduction: true,
        ))->toArray(),
        'created_by' => $this->creator->id,
    ]);
    $methodologyEntry = KbEntry::factory()->create([
        'topic_id' => $this->topic->id,
        'source_id' => $methodologySource->id,
        'created_by' => $this->creator->id,
    ]);
    $compiledEntry = KbEntry::factory()->create([
        'topic_id' => $this->topic->id,
        'source_id' => null,
        'created_by' => $this->creator->id,
    ]);

    expect($this->gate->isCleared($methodologyEntry->load('source'))->cleared)->toBeTrue()
        ->and($this->gate->isCleared($compiledEntry)->cleared)->toBeTrue();
});

it('clears protected sources once legal status is approved', function (): void {
    $source = KbSource::factory()->create([
        'source_type' => KbSourceType::SovietTextbook->value,
        'legal_status' => KbLegalStatus::Approved->value,
        'public_domain_basis' => 'PD basis on file',
        'created_by' => $this->creator->id,
    ]);
    $entry = KbEntry::factory()->create([
        'topic_id' => $this->topic->id,
        'source_id' => $source->id,
        'created_by' => $this->creator->id,
    ]);

    expect($this->gate->isCleared($entry->load('source'))->cleared)->toBeTrue();
});
