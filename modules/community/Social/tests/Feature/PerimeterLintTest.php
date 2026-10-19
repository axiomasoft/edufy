<?php

declare(strict_types=1);

use Edufy\Kernel\Support\ModulePath;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/support.php';

describe('Social perimeter lint inv 89', function (): void {
    it('has no direct SocKit table references outside allowed suffixes', function (): void {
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
});
