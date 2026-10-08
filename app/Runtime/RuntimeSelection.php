<?php

declare(strict_types=1);

namespace App\Runtime;

final readonly class RuntimeSelection
{
    public function __construct(public array $receipt) {}

    public static function fromReceipt(array $receipt): self
    {
        $verified = edufy_runtime_preflight($receipt['base_path']);
        foreach (['runtime', 'process', 'revision', 'composition_sha256', 'artifact_sha256'] as $key) {
            if ($receipt[$key] !== $verified[$key]) {
                throw new \RuntimeException('Runtime selection changed after preflight.');
            }
        }

        return new self($verified);
    }

    public function runtime(): string { return $this->receipt['runtime']; }
    public function process(): string { return $this->receipt['process']; }
    public function isProcess(string $process): bool { return $this->process() === $process; }
    public function ownsModule(string $module): bool { return in_array($module, $this->receipt['composition']['profiles'][$this->runtime()]['modules'], true); }
    public function composition(): array { return $this->receipt['composition']['profiles'][$this->runtime()]['processes'][$this->process()]; }
    public function isBuild(): bool { return $this->receipt['context'] === 'build'; }
}
