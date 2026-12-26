<?php

declare(strict_types=1);

/*
 * Blocking workspace static architecture rules (home of the retired root tests/Arch scans). The *Test.php files
 * next to this runner are the legacy Pest rules ported 1:1 (assertions unchanged; `Modules/` -> `modules/`, which also
 * fixes a vacuous scan: the root tests still pointed at the removed `Modules/` directory). This runner provides the
 * small Pest surface they use (it, expect()->toBe/toBeEmpty/toContain/not/and), base_path() and a File facade over the
 * filesystem — no Laravel application. STATIC_ARCH_ROOT points the scan at a disposable copy (negatives).
 *   php tools/tests/static-arch/run.php            exit 0 all rules hold, 1 violation(s), 2 runner error
 */

namespace EdufyTools\StaticArch {
    final class File
    {
        /** @return list<\SplFileInfo> */
        public static function allFiles(string $dir): array
        {
            if (! is_dir($dir)) {
                throw new \RuntimeException("static-arch: {$dir} does not exist (a scan of nothing is not a pass)");
            }
            $out = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile() && ! str_contains($f->getPathname(), '/vendor/')) {
                    $out[] = $f;
                }
            }
            usort($out, static fn (\SplFileInfo $a, \SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()));

            return $out;
        }

        public static function get(string $path): string
        {
            $s = file_get_contents($path);
            if ($s === false) {
                throw new \RuntimeException("static-arch: cannot read {$path}");
            }

            return $s;
        }
    }

    final class Failure extends \RuntimeException {}

    final class Expectation
    {
        private bool $negate = false;

        public function __construct(private mixed $value) {}

        public function __get(string $name): self
        {
            if ($name === 'not') {
                $this->negate = ! $this->negate;

                return $this;
            }
            throw new \LogicException("expect()->{$name}");
        }

        public function and(mixed $value): self
        {
            return new self($value);
        }

        public function extend(string $name, \Closure $closure): self
        {
            return $this;
        }

        private function check(bool $ok, string $what): self
        {
            if ($ok === $this->negate) {
                throw new Failure(($this->negate ? 'not ' : '').$what.'; got '.substr((string) json_encode($this->value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 4000));
            }
            $this->negate = false;

            return $this;
        }

        public function toBe(mixed $expected): self
        {
            return $this->check($this->value === $expected, 'toBe '.json_encode($expected));
        }

        public function toBeEmpty(): self
        {
            return $this->check(empty($this->value), 'toBeEmpty');
        }

        public function toContain(string $needle): self
        {
            return $this->check(is_string($this->value) && str_contains($this->value, $needle), "toContain {$needle}");
        }
    }

    final class Registry
    {
        /** @var list<array{string, string, \Closure}> */
        public static array $tests = [];

        public static string $file = '';
    }
}

namespace {
    use EdufyTools\StaticArch\Expectation;
    use EdufyTools\StaticArch\Failure;
    use EdufyTools\StaticArch\File;
    use EdufyTools\StaticArch\Registry;

    $root = getenv('STATIC_ARCH_ROOT') ?: dirname(__DIR__, 3);
    require dirname(__DIR__, 2).'/vendor/autoload.php';   // tools/vendor (nikic/php-parser)

    function it(string $name, Closure $test): void
    {
        Registry::$tests[] = [Registry::$file, $name, $test];
    }

    function expect(mixed $value = null): Expectation
    {
        return new Expectation($value);
    }

    function base_path(string $path = ''): string
    {
        $root = rtrim((string) (getenv('STATIC_ARCH_ROOT') ?: dirname(__DIR__, 3)), '/');

        return $path === '' ? $root : $root.'/'.ltrim($path, '/');
    }

    $selfAudit = in_array('--self-audit', array_slice($argv, 1), true);
    if ($selfAudit) {
        $auditViolations = [];
        foreach (glob(base_path('tools/bin/*')) ?: [] as $bin) {
            if (! is_file($bin)) {
                continue;
            }
            $text = File::get($bin);
            $rel = substr($bin, strlen(base_path()) + 1);
            if (preg_match('/^\s*set\s+\+e\b/m', $text) === 1) {
                $auditViolations[] = "{$rel}: contains forbidden `set +e`";
            }
        }
        if ($auditViolations !== []) {
            foreach ($auditViolations as $v) {
                echo "FAIL self-audit: {$v}\n";
            }
            exit(1);
        }
        echo "ok   self-audit: tools/bin clean\n";
    }

    $files = glob(__DIR__.'/*Test.php') ?: [];
    sort($files);
    foreach ($files as $f) {
        Registry::$file = basename($f);
        require $f;
    }
    if (Registry::$tests === []) {
        fwrite(STDERR, "static-arch: no rules discovered\n");
        exit(2);
    }
    $failed = 0;
    $errors = 0;
    foreach (Registry::$tests as [$file, $name, $test]) {
        try {
            $test();
            echo "ok   {$file}: {$name}\n";
        } catch (Failure $e) {
            $failed++;
            echo "FAIL {$file}: {$name}\n     ".$e->getMessage()."\n";
        } catch (Throwable $e) {
            $errors++;
            echo "ERR  {$file}: {$name}\n     ".get_class($e).': '.$e->getMessage()."\n";
        }
    }
    printf("static-arch: %d rules, %d failed, %d errors (root %s)\n", count(Registry::$tests), $failed, $errors, base_path());
    exit($errors > 0 ? 2 : ($failed > 0 ? 1 : 0));
}
