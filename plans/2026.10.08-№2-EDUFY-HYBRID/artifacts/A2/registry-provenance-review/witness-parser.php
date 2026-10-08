<?php
// Test adapter delegates every operation to the actual private production parser.
$registryRepository = dirname(__DIR__, 5);
require $registryRepository.'/storage/hybrid/registry-provenance-review/files/vendor/autoload.php';
class_exists(Edufy\Kernel\KernelServiceProvider::class);
class_exists(Illuminate\Container\Container::class);
final class BoundedWitnessParser
{
    private Edufy\Kernel\KernelServiceProvider $kernel;
    public function __construct(string $bytes)
    {
        $this->kernel = new Edufy\Kernel\KernelServiceProvider(new Illuminate\Container\Container);
        (new ReflectionMethod($this->kernel, 'witnessLex'))->invoke($this->kernel, $bytes);
    }
    public function extract(string $provider): array
    {
        return (new ReflectionMethod($this->kernel, 'witnessExtract'))->invoke($this->kernel, $provider);
    }
    public function exact(string $provider, string $id, string $reader): array
    {
        return (new ReflectionMethod($this->kernel, 'witnessExact'))->invoke($this->kernel, $provider, $id, $reader);
    }
    public static function bind(array $witness, Closure $factory, string $path, string $hash): void
    {
        (new ReflectionMethod(Edufy\Kernel\KernelServiceProvider::class, 'witnessBind'))->invoke(null, $witness, $factory, $path, $hash);
    }
}
