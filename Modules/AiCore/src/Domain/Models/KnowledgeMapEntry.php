<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Database\Factories\KnowledgeMapEntryFactory;
use AiCore\Infrastructure\Lifecycle\GuardsPersonalArtifactWrites;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;

/**
 * @property bool $excluded_from_aggregate
 * @property CarbonImmutable|null $tombstoned_at
 * @property string|null $source_school_id
 * @property string $id
 * @property string $student_id
 * @property string $discipline_id
 * @property string|null $kb_topic_id
 * @property string $topic
 * @property string|null $subtopic
 * @property float $mastery
 * @property int $sessions_count
 * @property int $error_count
 * @property array<string, mixed>|null $error_patterns
 * @property CarbonImmutable|null $last_practiced_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_knowledge_map')]
final class KnowledgeMapEntry extends Model
{
    use GuardsPersonalArtifactWrites;

    /** @use HasFactory<KnowledgeMapEntryFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'excluded_from_aggregate' => 'boolean',
            'tombstoned_at' => 'immutable_datetime',
            'mastery' => 'float',
            'error_patterns' => 'array',
            'last_practiced_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): KnowledgeMapEntryFactory
    {
        return KnowledgeMapEntryFactory::new();
    }

    public function toData(): KnowledgeMapEntryData
    {
        return new KnowledgeMapEntryData(
            id: (string) $this->id,
            studentId: (string) $this->student_id,
            disciplineId: (string) $this->discipline_id,
            kbTopicId: $this->kb_topic_id !== null ? (string) $this->kb_topic_id : null,
            mastery: (float) $this->mastery,
            lastPracticedAt: $this->last_practiced_at,
        );
    }
}
