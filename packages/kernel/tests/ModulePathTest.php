<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tests;

use Edufy\Kernel\Support\ModulePath;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ModulePathTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/edufy-modulepath-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/modules/school/Journal/src', 0777, true);
        mkdir($this->root.'/modules/school/Twice', 0777, true);
        mkdir($this->root.'/modules/other/Twice', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['modules/school/Journal/src', 'modules/school/Journal', 'modules/school/Twice', 'modules/other/Twice', 'modules/school', 'modules/other', 'modules', ''] as $dir) {
            @rmdir($this->root.'/'.$dir);
        }
    }

    public function test_resolves_module_and_sub_path_without_knowing_the_service(): void
    {
        self::assertSame($this->root.'/modules/school/Journal', ModulePath::resolve($this->root, 'Journal'));
        self::assertSame($this->root.'/modules/school/Journal/src/X.php', ModulePath::resolve($this->root.'/', '/Journal/src/X.php'));
    }

    public function test_rejects_missing_module(): void
    {
        $this->expectException(LogicException::class);
        ModulePath::resolve($this->root, 'Missing/src');
    }

    public function test_rejects_ambiguous_module(): void
    {
        $this->expectException(LogicException::class);
        ModulePath::resolve($this->root, 'Twice');
    }

    public function test_rejects_invalid_or_glob_module_names(): void
    {
        foreach (['*', '../x', 'journal', ''] as $name) {
            try {
                ModulePath::resolve($this->root, $name);
                self::fail("accepted '{$name}'");
            } catch (LogicException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
