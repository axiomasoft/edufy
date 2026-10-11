<?php

declare(strict_types=1);

namespace Social\Tests\Feature;

use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Tests\Feature\PrivacyReviewFixtures;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Social\Application\Posts\PublishPost;
use Social\Application\Privacy\ConsentRevocationReview;
use Social\Contracts\SocialSurface;
use Social\Domain\Models\ConsentReviewResolution;
use Social\Infrastructure\Drivers\FakeSocialDriver;
use Tests\TestCase;

final class ConsentRevocationReviewTest extends TestCase
{
    use PrivacyReviewFixtures, RefreshDatabase;

    public function test_computed_public_targets_human_resolution_retry_scope_and_sla(): void
    {
        $this->privacyFixtures();
        config(['social.driver' => 'fake']);
        $this->consent('media_publication', $this->schoolA, true);
        $this->consent('media_publication', $this->schoolB, true);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), fn () => SchoolEnrollment::factory()->create(['school_id' => $this->schoolA, 'student_id' => $this->student]));
        $publish = fn (string $school, bool $about, SocialSurface $surface) => app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(PublishPost::class)->handle(authorUserId: $this->parent, surface: $surface,
            schoolId: $school, body: 'published', aboutStudentId: $about ? $this->student : null,
            depictedStudentIds: $about ? null : [$this->student]));
        $depicted = $publish($this->schoolA, false, SocialSurface::SchoolPublic);
        $about = $publish($this->schoolA, true, SocialSurface::SchoolPublic);
        $publish($this->schoolA, false, SocialSurface::ClassCommunity);
        $publish($this->schoolB, false, SocialSurface::SchoolPublic);
        $episode = $this->consent('media_publication', $this->schoolA);
        $this->consent('media_publication', $this->schoolA); // repeat delivery/streak is one episode
        $this->travel(73)->hours();
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function () use ($episode, $depicted, $about): void {
            $review = app(ConsentRevocationReview::class);
            self::assertCount(2, $review->pending($this->student, $this->reviewer));
            self::assertCount(2, $review->queue($this->reviewer));
            self::assertCount(2, $review->queue($this->reviewer, overdueOnly: true));
            self::assertCount(2, $review->overdue($this->student, $this->reviewer));
            self::assertSame('published', app(FakeSocialDriver::class)->posts[$depicted->sockit_post_ref]['status']);
            $resolved = $review->resolve($this->student, $episode, $depicted->id, $this->reviewer, 'hide', 'Verified depiction');
            self::assertSame($resolved->id, $review->resolve($this->student, $episode, $depicted->id, $this->reviewer, 'hide', 'Verified depiction')->id);
            self::assertSame('hidden', app(FakeSocialDriver::class)->posts[$depicted->sockit_post_ref]['status']);
            self::assertCount(1, $review->overdue($this->student, $this->reviewer));
            $review->resolve($this->student, $episode, $about->id, $this->reviewer, 'retain', 'Name belongs to another person');
            self::assertSame([], $review->overdue($this->student, $this->reviewer));
            self::assertSame(2, ConsentReviewResolution::query()->count());
            try {
                $review->resolve($this->student, $episode, $about->id, $this->reviewer, 'hide', 'Conflict');
                self::fail('Conflicting decision accepted');
            } catch (ValidationException) {
                self::assertSame('published', app(FakeSocialDriver::class)->posts[$about->sockit_post_ref]['status']);
            }
        });
        $this->consent('media_publication', $this->schoolA, true);
        $newEpisode = $this->consent('media_publication', $this->schoolA);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolA), function () use ($newEpisode, $about): void {
            $pending = app(ConsentRevocationReview::class)->pending($this->student, $this->reviewer);
            self::assertCount(1, $pending);
            self::assertSame($newEpisode, $pending[0]['episode_id']);
            self::assertSame($about->id, $pending[0]['target_id']);
        });
        $this->expectException(AuthorizationException::class);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->schoolB), fn () => app(ConsentRevocationReview::class)->pending($this->student, $this->reviewer));
    }
}
