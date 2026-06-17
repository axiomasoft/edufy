<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\AI\CrisisEvent;
use App\Models\AI\Session;
use App\Models\AI\VlmResult;
use App\Models\Analytics\ParentDashboard;
use App\Models\Course\Course;
use App\Models\Course\CourseStep;
use App\Models\Course\StudentCourseProgress;
use App\Models\Identity\ClassSubject;
use App\Models\Identity\Consent;
use App\Models\Identity\KnowledgeMap;
use App\Models\Identity\ParentLink;
use App\Models\Identity\SchoolStaff;
use App\Models\Identity\StudentEnrollment;
use App\Models\Identity\StudentProfile;
use App\Models\Lesson\Assignment;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonMedia;
use App\Models\Lesson\LessonScreenshot;
use App\Models\Lesson\SessionTask;
use App\Models\Tutoring\LearningGoal;
use App\Models\Tutoring\TutoringRegistration;
use App\Models\Tutoring\TutorSchedule;
use App\Models\Tutoring\TutorStudent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Дымовой тест операционного контура (Identity/Course/Tutoring/Lesson/AI/Analytics): каждая
 * модель пишется через фабрику; отдельно проверены циклические связи lessons ↔ ai_sessions и
 * tut_students ↔ tut_goals.
 */
final class OperationalContourSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Схема включает pgvector-таблицу (lib_embeddings) — без расширения пропускаем класс.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function operationalModels(): array
    {
        return [
            'StudentProfile' => [StudentProfile::class],
            'KnowledgeMap' => [KnowledgeMap::class],
            'SchoolStaff' => [SchoolStaff::class],
            'ClassSubject' => [ClassSubject::class],
            'StudentEnrollment' => [StudentEnrollment::class],
            'ParentLink' => [ParentLink::class],
            'Consent' => [Consent::class],
            'Course' => [Course::class],
            'CourseStep' => [CourseStep::class],
            'StudentCourseProgress' => [StudentCourseProgress::class],
            'TutoringRegistration' => [TutoringRegistration::class],
            'TutorStudent' => [TutorStudent::class],
            'TutorSchedule' => [TutorSchedule::class],
            'LearningGoal' => [LearningGoal::class],
            'Lesson' => [Lesson::class],
            'Assignment' => [Assignment::class],
            'SessionTask' => [SessionTask::class],
            'LessonMedia' => [LessonMedia::class],
            'LessonScreenshot' => [LessonScreenshot::class],
            'Session' => [Session::class],
            'VlmResult' => [VlmResult::class],
            'CrisisEvent' => [CrisisEvent::class],
            'ParentDashboard' => [ParentDashboard::class],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('operationalModels')]
    public function test_factory_persists_model(string $model): void
    {
        $instance = $model::factory()->create();

        $this->assertTrue($instance->exists);
        $this->assertDatabaseHas($instance->getTable(), [$instance->getKeyName() => $instance->getKey()]);
    }

    public function test_lesson_ai_session_cycle(): void
    {
        $session = Session::factory()->create();
        $lesson = Lesson::factory()->create(['ai_session_id' => $session->id]);

        $this->assertTrue($lesson->aiSession->is($session));
    }

    public function test_tutor_student_primary_goal_cycle(): void
    {
        $student = TutorStudent::factory()->create();
        $goal = LearningGoal::factory()->create(['tutor_student_id' => $student->id]);
        $student->update(['primary_goal_id' => $goal->id]);

        $this->assertTrue($student->fresh()->primaryGoal->is($goal));
        $this->assertTrue($goal->tutorStudent->is($student));
    }
}
