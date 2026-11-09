<?php

declare(strict_types=1);

use Analytics\Domain\Models\ParentDigest;
use Edufy\Kernel\Support\ModulePath;
use Illuminate\Support\Facades\File;
use Messenger\Domain\Models\HeldMessage;
use Moderation\Domain\Models\Report;
use Platform\Infrastructure\Isolation\CommunicationsPerimeterModelList;
use Showcase\Domain\Models\EnrollmentRequest;
use Social\Domain\Models\PostMeta;

require_once __DIR__.'/Communications/support.php';

describe('Communications perimeter lint inv 80', function (): void {
    it('lists every communications personal-data model in the explicit allowlist', function (): void {
        $models = CommunicationsPerimeterModelList::models();

        expect($models)->toContain(HeldMessage::class)
            ->and($models)->toContain(EnrollmentRequest::class)
            ->and($models)->toContain(ParentDigest::class);
    });

    it('flags models outside the allowlist when referenced from government code', function (): void {
        $sample = '<?php namespace Gov\\Bad; use Moderation\\Domain\\Models\\Report; class X { public function run() { return Report::query()->count(); } }';

        expect(CommunicationsPerimeterModelList::scanForViolations(source: $sample))
            ->toContain(Report::class);
    });

    it('negative ritual: adding a communications model reference to government code violates the linter', function (): void {
        $violations = CommunicationsPerimeterModelList::scanForViolations(
            source: '<?php use Social\\Domain\\Models\\PostMeta; PostMeta::query();',
        );

        expect($violations)->toContain(PostMeta::class);
    });
});

describe('Communications perimeter lint inv 89', function (): void {
    it('has no direct SocKit or Chatom table references outside allowed suffixes', function (): void {
        $matches = [];

        foreach (['Social/src', 'Clubs/src', 'Showcase/src', 'Messenger/src', 'Moderation/src'] as $modulePath) {
            foreach (File::allFiles(ModulePath::resolve(base_path(), $modulePath)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relative = str_replace(base_path().'/', '', $file->getPathname());
                if (preg_match('#/Contracts/|/Infrastructure/Drivers/#', $relative) === 1) {
                    continue;
                }

                $source = File::get($file->getPathname());
                if (preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', $source) === 1) {
                    $matches[] = $relative;
                }
            }
        }

        expect($matches)->toBe([]);
    });

    it('detects package table embed references in scanned source', function (): void {
        expect(preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', 'sockit_posts'))->toBe(1);
    });

    it('negative ritual: sockit_group_ref remains allowed while sockit_posts is forbidden', function (): void {
        expect(preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', 'sockit_group_ref'))->toBe(0)
            ->and(preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', 'chatom_messages'))->toBe(1);
    });
});
