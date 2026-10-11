<?php

declare(strict_types=1);

namespace Tests\System\Fixtures;

use ContentStudio\Application\Knowledge\Publication\PublishEntry;
use ContentStudio\Application\Knowledge\Publication\SubmitEntry;
use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Domain\Knowledge\ValueObjects\ExtractionChecklist;
use Contingent\Contracts\PrescreenPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Database\Factories\UserRecords;
use Illuminate\Database\Seeder;
use SchoolOrg\Database\Factories\OrgRecords;

/** Moved from module database/seeders in A2.5: cross-service demo/test fixture (pending:A5.1 system tests). */
final class KbDemoCorpusSeeder extends Seeder
{
    public const DEMO_DISCIPLINE_CODE = 'DEMO-MATH-7';

    /** @var list<string> */
    public const DEMO_TOPIC_KEYS = [
        'demo.math.7.linear-equations',
        'demo.math.7.fractions',
        'demo.math.7.geometry-basics',
    ];

    public function run(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), operation: function (): void {
            $prescreen = \Mockery::mock(PrescreenPort::class);
            $prescreen->shouldReceive('start')->andReturn(['verdict' => 'allow']);
            app()->instance(PrescreenPort::class, $prescreen);

            $discipline = OrgRecords::firstOrCreateDiscipline(
                code: self::DEMO_DISCIPLINE_CODE,
                values: ['name' => 'Демо: математика (7 класс)', 'is_active' => true],
            );

            $creator = UserRecords::create();
            $moderator = UserRecords::create();

            $source = KbSource::query()->firstOrCreate(
                attributes: ['title' => 'Демо-корпус: извлечённая методика (7 класс)'],
                values: [
                    'source_type' => KbSourceType::ExtractedMethodology->value,
                    'legal_status' => 'unreviewed',
                    'extraction_method' => (new ExtractionChecklist(
                        ownWords: true,
                        ownExamples: true,
                        ownTypology: true,
                        multiSourceSynthesis: true,
                        noSourceStructureReproduction: true,
                    ))->toArray(),
                    'created_by' => $creator->id,
                ],
            );

            foreach (self::DEMO_TOPIC_KEYS as $index => $topicKey) {
                $topic = KbTopic::query()->firstOrCreate(
                    attributes: ['topic_key' => $topicKey],
                    values: [
                        'title' => 'Демо тема '.($index + 1),
                        'discipline_id' => $discipline->id,
                        'default_age_min' => 12,
                        'default_age_max' => 13,
                        'is_active' => true,
                    ],
                );

                if (KbEntry::query()
                    ->where('topic_id', $topic->id)
                    ->where('status', KbEntryStatus::Published->value)
                    ->exists()) {
                    continue;
                }

                $entry = KbEntry::factory()->create([
                    'topic_id' => $topic->id,
                    'source_id' => $source->id,
                    'scope_type' => null,
                    'scope_id' => null,
                    'age_min' => 12,
                    'age_max' => 13,
                    'mode' => KbEntryMode::Additive->value,
                    'status' => KbEntryStatus::Draft->value,
                    'created_by' => $creator->id,
                    'content' => [
                        'schema_version' => 1,
                        'sections' => [['kind' => 'method', 'body' => ['demo' => $topicKey]]],
                    ],
                ]);

                app(SubmitEntry::class)->execute(entryId: $entry->id, actorId: $creator->id);
                app(PublishEntry::class)->execute(
                    entryId: $entry->id,
                    actorId: $moderator->id,
                    payload: [
                        'moderated_by' => $moderator->id,
                        'moderated_at' => now('UTC')->toIso8601String(),
                    ],
                );
            }
        });
    }
}
