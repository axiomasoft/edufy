<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\Organization\SchoolPlan;
use App\Enums\Organization\SchoolType;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Education\Methodology;
use App\Models\Library\DigitalTextbook;
use App\Models\Library\DigitizationJob;
use App\Models\Library\DigitizationRequest;
use App\Models\Library\MaterialEmbedding;
use App\Models\Library\TextbookPage;
use App\Models\Organization\Ministry;
use App\Models\Organization\Region;
use App\Models\Organization\School;
use App\Models\Organization\SchoolClass;
use App\Models\Program\Program;
use App\Models\Program\ProgramDiscipline;
use App\Models\Program\ProgramMaterial;
use App\Models\Program\ProgramOverride;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Дымовой тест справочного контура: каждая модель создаётся через фабрику и реально пишется
 * в БД (проверяет цепочки FK, циклические связи и касты). lib_embeddings проверяется отдельно,
 * т.к. требует pgvector.
 */
final class ReferenceContourSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Справочный контур включает таблицу с pgvector (`lib_embeddings`). Если в текущем образе
     * PostgreSQL расширение недоступно — пропускаем весь класс, а не валим миграции.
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
    public static function referenceModels(): array
    {
        return [
            'Region' => [Region::class],
            'Ministry' => [Ministry::class],
            'School' => [School::class],
            'SchoolClass' => [SchoolClass::class],
            'Methodology' => [Methodology::class],
            'Discipline' => [Discipline::class],
            'Material' => [Material::class],
            'Program' => [Program::class],
            'ProgramDiscipline' => [ProgramDiscipline::class],
            'ProgramMaterial' => [ProgramMaterial::class],
            'ProgramOverride' => [ProgramOverride::class],
            'DigitalTextbook' => [DigitalTextbook::class],
            'TextbookPage' => [TextbookPage::class],
            'DigitizationRequest' => [DigitizationRequest::class],
            'DigitizationJob' => [DigitizationJob::class],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('referenceModels')]
    public function test_factory_persists_model(string $model): void
    {
        $instance = $model::factory()->create();

        $this->assertTrue($instance->exists);
        $this->assertDatabaseHas($instance->getTable(), ['id' => $instance->getKey()]);
    }

    public function test_material_embedding_persists_with_pgvector(): void
    {
        $embedding = MaterialEmbedding::factory()->create();

        $this->assertDatabaseHas($embedding->getTable(), ['id' => $embedding->getKey()]);
    }

    public function test_discipline_self_reference(): void
    {
        $parent = Discipline::factory()->create();
        $child = Discipline::factory()->create(['parent_id' => $parent->id]);

        $this->assertTrue($child->parent->is($parent));
        $this->assertTrue($parent->children->contains($child));
    }

    public function test_program_inherits_from_parent_program(): void
    {
        $base = Program::factory()->create();
        $regional = Program::factory()->create(['parent_program_id' => $base->id]);

        $this->assertTrue($regional->parent->is($base));
        $this->assertTrue($base->children->contains($regional));
    }

    public function test_school_enum_casts(): void
    {
        $school = School::factory()->create();

        $this->assertInstanceOf(SchoolType::class, $school->type);
        $this->assertInstanceOf(SchoolPlan::class, $school->plan);
    }
}
