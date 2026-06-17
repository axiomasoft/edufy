<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Organization\School;
use App\Models\User\User;
use App\Permissions\ContentPermission;
use App\Permissions\LessonPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Интеграция AzGuard: роли из app/Roles раздают права панели app; super-admin — wildcard;
 * ученик не может создавать уроки; scoped-роль привязывает учителя к школе.
 */
final class AzGuardIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase очищает таблицу roles — синхронизируем классы ролей в каждом тесте.
        $this->artisan('guard:sync-roles')->assertExitCode(0);
    }

    public function test_teacher_role_grants_lesson_permissions(): void
    {
        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');

        $this->assertTrue($teacher->hasRole('teacher'));
        $this->assertTrue($teacher->hasPermission('app.lessons.create'));
        $this->assertTrue($teacher->hasPermission(LessonPermission::Start));
        $this->assertFalse($teacher->hasPermission('app.content.manage'));
    }

    public function test_super_admin_has_wildcard_access(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        $this->assertTrue($admin->hasPermission(ContentPermission::Manage));
        $this->assertTrue($admin->hasPermission('app.lessons.delete'));
    }

    public function test_student_cannot_create_lessons(): void
    {
        $student = User::factory()->create();
        $student->assignRole('student');

        $this->assertTrue($student->hasPermission('app.lessons.view'));
        $this->assertFalse($student->hasPermission('app.lessons.create'));
    }

    public function test_scoped_role_binds_teacher_to_school(): void
    {
        $teacher = User::factory()->create();
        $schoolA = School::factory()->create();
        $schoolB = School::factory()->create();

        $teacher->assignScopedRole('teacher', $schoolA);

        $this->assertTrue($teacher->hasScopedRole('teacher', $schoolA));
        $this->assertFalse($teacher->hasScopedRole('teacher', $schoolB));
    }
}
