<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Contracts\PersonalArtifactWriter;
use Illuminate\Database\Eloquent\Model;

/** @phpstan-require-extends Model */
trait GuardsPersonalArtifactWrites
{
    public function save(array $options = [])
    {
        $student = $this->getAttribute('student_id');
        $school = $this->getAttribute('source_school_id') ?? $this->getAttribute('school_id');
        if (! is_string($student)) {
            return parent::save($options);
        }

        return app(PersonalArtifactWriter::class)->write(studentId: $student, schoolId: is_string($school) ? $school : null,
            operation: fn () => parent::save($options));
    }
}
