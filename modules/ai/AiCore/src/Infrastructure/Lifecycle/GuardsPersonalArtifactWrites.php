<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Lifecycle;

use AiCore\Application\Ports\Identity\ConsentHistory;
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

        return app(ConsentHistory::class)->synchronized(studentId: $student, operation: function () use ($student, $school, $options) {
            app(ConsentRevocationHandler::class)->assertProfileUpdatesAllowed(studentId: $student,
                schoolId: is_string($school) ? $school : null);

            return parent::save($options);
        });
    }
}
