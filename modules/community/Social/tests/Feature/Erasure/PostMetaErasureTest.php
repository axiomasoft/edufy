<?php

declare(strict_types=1);

namespace Social\Tests\Feature\Erasure;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Social\Application\Ports\Platform\ErasurePortResult;
use Social\Application\Ports\Platform\LifecycleSchoolDirectory;
use Social\Contracts\SocialPort;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PostMeta;
use Social\Infrastructure\Erasure\SocialErasureHandler;

final class PostMetaErasureTest extends ServiceTestCase
{
    use RefreshDatabase;

    private string $applicationBasePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->applicationBasePath = $this->app->basePath();
        // Exercise the closed legacy handler only in this isolated test catalog.
        $fixture = storage_path('social-erasure-app-'.bin2hex(random_bytes(5)));
        mkdir($fixture.'/bootstrap/catalog', 0o700, true);
        foreach (['modules.json', 'data-ownership.json', 'capabilities.json'] as $file) {
            copy(ServiceCatalog::path($file), $fixture.'/bootstrap/catalog/'.$file);
        }
        $catalog = ServiceCatalog::read('capabilities.json');
        $catalog['capabilities']['community.infrastructure.erasure.socialerasurehandler.erase'] = ['available' => true, 'owner' => 'community'];
        file_put_contents($fixture.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->applicationBasePath);
        parent::tearDown();
    }

    public function test_erases_posts_which_only_depict_the_subject_and_keeps_other_posts(): void
    {
        $school = (string) Str::uuid7();
        $otherSchool = (string) Str::uuid7();
        $subject = (string) Str::uuid7();
        $another = (string) Str::uuid7();
        $tenant = app(TenantContext::class);
        $posts = $tenant->runFor(new TenantKey('school', $school), function () use ($school, $subject, $another): array {
            $depicted = PostMeta::factory()->create(['school_id' => $school, 'sockit_post_ref' => 'depicted', 'depicted_student_ids' => [$subject]]);
            $about = PostMeta::factory()->create(['school_id' => $school, 'sockit_post_ref' => 'about', 'about_student_id' => $subject]);
            $untouched = PostMeta::factory()->create(['school_id' => $school, 'sockit_post_ref' => 'unrelated', 'depicted_student_ids' => [$another]]);
            Poll::factory()->create(['sockit_post_ref' => 'depicted', 'question' => 'Personal question']);

            return compact('depicted', 'about', 'untouched');
        });
        $posts['foreign'] = $tenant->runFor(new TenantKey('school', $otherSchool), fn (): PostMeta => PostMeta::factory()->create([
            'school_id' => $otherSchool, 'sockit_post_ref' => 'foreign', 'depicted_student_ids' => [$subject],
        ]));
        $port = Mockery::mock(SocialPort::class);
        $port->shouldReceive('erase')->twice()->with($subject)->andReturn(new ErasurePortResult(true, true));
        $schools = Mockery::mock(LifecycleSchoolDirectory::class);
        $schools->shouldReceive('schoolIds')->twice()->andReturn([$school]);
        $handler = new SocialErasureHandler($port, $tenant, $schools);

        $first = $handler->erase($subject);
        self::assertSame(3, $first->counts['host_rows_anonymized']);
        $tenant->runFor(new TenantKey('school', $school), function () use ($posts, $another): void {
            foreach (['depicted', 'about'] as $key) {
                self::assertNull($posts[$key]->fresh()->about_student_id);
                self::assertNull($posts[$key]->fresh()->depicted_student_ids);
            }
            self::assertSame([$another], $posts['untouched']->fresh()->depicted_student_ids);
            self::assertSame('', Poll::query()->where('sockit_post_ref', 'depicted')->value('question'));
        });
        $tenant->runFor(new TenantKey('school', $otherSchool), function () use ($posts, $subject): void {
            self::assertSame([$subject], $posts['foreign']->fresh()->depicted_student_ids);
        });
        self::assertSame(0, $handler->erase($subject)->counts['host_rows_anonymized']);
    }
}
