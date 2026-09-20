<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Contracts\KnowledgeMapEntryData;
use AiCore\Database\Factories\KnowledgeMapEntryFactory;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;

#[PersonalData(subject: 'student_id')]
#[Table(name: 'idt_knowledge_map')]
final class KnowledgeMapEntry extends Model
{
    /** @use HasFactory<KnowledgeMapEntryFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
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
        $lastPracticed = $this->last_practiced_at;
        $lastPracticedAt = $lastPracticed === null
            ? null
            : ($lastPracticed instanceof DateTimeImmutable
                ? $lastPracticed
                : DateTimeImmutable::createFromInterface($lastPracticed));

        return new KnowledgeMapEntryData(
            id: (string) $this->id,
            studentId: (string) $this->student_id,
            disciplineId: (string) $this->discipline_id,
            kbTopicId: $this->kb_topic_id !== null ? (string) $this->kb_topic_id : null,
            mastery: (float) $this->mastery,
            lastPracticedAt: $lastPracticedAt,
        );
    }
}
