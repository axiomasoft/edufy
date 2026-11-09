<?php

declare(strict_types=1);

use Edufy\Kernel\Support\ModulePath;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 89', function (): void {
    it('detector returns zero on a clean codebase slice', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        $matches = [];
        foreach (['Social/src', 'Clubs/src', 'Showcase/src', 'Messenger/src'] as $modulePath) {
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

    it('detector returns module files referencing package tables directly', function (): void {
        $sample = '<?php namespace Bad; class X { public string $table = "sockit_posts"; }';
        expect(preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', $sample))->toBe(1);
    });

    it('negative ritual: direct package table names fail the perimeter lint pattern', function (): void {
        expect(preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', 'sockit_posts'))->toBe(1)
            ->and(preg_match('/\b(?:chatom_|sockit_)(?!.*_ref\b)/', 'sockit_post_ref'))->toBe(0);
    });
});
