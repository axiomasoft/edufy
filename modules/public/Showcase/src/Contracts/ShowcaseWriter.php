<?php

declare(strict_types=1);

namespace Showcase\Contracts;

interface ShowcaseWriter
{
    /** @param array<string, mixed>|null $settings */
    public function createSite(string $schoolId, string $slug, string $title, ?array $settings = null): string;

    public function publishSite(string $siteId, string $actorId): void;

    /** @param array<int, mixed> $blocks */
    public function upsertPage(string $siteId, string $slug, string $title, array $blocks, int $sortOrder = 0): string;

    public function publishPage(string $pageId, string $actorId): void;

    public function submitRequest(
        string $siteId,
        string $parentName,
        string $phone,
        ?string $email = null,
        ?string $comment = null,
        ?string $studentUserId = null,
        ?string $actorId = null,
    ): string;

    public function registerRequest(
        string $siteId,
        string $parentName,
        string $phone,
        string $actorId,
        ?string $email = null,
        ?int $childGrade = null,
        ?string $comment = null,
        ?string $studentUserId = null,
    ): string;

    public function takeInReview(string $requestId, string $actorId, ?int $childGrade = null): void;

    public function supplementChildGrade(string $requestId, string $actorId, int $childGrade): void;

    public function approve(string $requestId, string $actorId): void;

    public function reject(string $requestId, string $actorId, ?string $reason = null): void;

    public function cancel(string $requestId, string $actorId): void;

    public function activate(
        string $requestId,
        string $studentId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
    ): void;
}
