<?php

declare(strict_types=1);

namespace EdufyTools\PhpStan\Rules;

use EdufyTools\PhpStan\Collectors\AzGuardPermissionCollector;
use EdufyTools\PhpStan\Collectors\CallEdgeCollector;
use EdufyTools\PhpStan\Collectors\CapabilityUseCollector;
use EdufyTools\PhpStan\Collectors\ContainerPortBindingCollector;
use EdufyTools\PhpStan\Collectors\EloquentTableAccessCollector;
use EdufyTools\PhpStan\Collectors\McpToolBindingCollector;
use EdufyTools\PhpStan\Collectors\RlsMigrationCollector;
use EdufyTools\PhpStan\Collectors\TariffGateCollector;
use EdufyTools\PhpStan\Collectors\WireHandlerBindingCollector;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use RuntimeException;

use function EdufyTools\astFactsWrite;

require_once dirname(__DIR__, 2).'/bin/lib/ast-facts.php';

/** @implements Rule<CollectedDataNode> */
final class ExportAstFactsRule implements Rule
{
    public function __construct(private string $service, private string $outputPath, private string $repoRoot, private array $vendorMirrorMap) {}

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    private function normalize(string $path): string
    {
        foreach ($this->vendorMirrorMap as $prefix => $relative) {
            if (str_starts_with($path, $prefix)) {
                $path = $relative.substr($path, strlen($prefix));
                break;
            }
        }
        $root = rtrim($this->repoRoot, '/').'/';
        if ($this->repoRoot !== '' && str_starts_with($path, $root)) {
            $path = substr($path, strlen($root));
        }
        if ((! str_starts_with($path, "modules/{$this->service}/") && ! str_starts_with($path, "apps/{$this->service}/"))
            || str_contains($path, '/vendor/') || str_contains($path, '/../')) {
            throw new RuntimeException('Unmapped AST source path: '.$path);
        }

        return $path;
    }

    /** The final bytewise tie-breaker distinguishes multiple facts at the same source location. */
    private function sortRows(array &$rows): void
    {
        usort($rows, static fn (array $a, array $b): int => strcmp($a['file'], $b['file'])
            ?: ($a['line'] <=> $b['line'])
            ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($this->outputPath === '') {
            return [];
        }
        $collectors = [
            'wire_handlers' => WireHandlerBindingCollector::class,
            'container_bindings' => ContainerPortBindingCollector::class,
            'table_accesses' => EloquentTableAccessCollector::class,
            'call_edges' => CallEdgeCollector::class,
            'capability_uses' => CapabilityUseCollector::class,
            'rls_migrations' => RlsMigrationCollector::class,
            'azguard_permissions' => AzGuardPermissionCollector::class,
            'tariff_gates' => TariffGateCollector::class,
            'mcp_tool_bindings' => McpToolBindingCollector::class,
        ];
        $staging = ['service' => $this->service];
        $gaps = [];
        foreach ($collectors as $section => $collector) {
            $rows = [];
            foreach ($node->get($collector) as $path => $batches) {
                $file = $this->normalize($path);
                foreach ($batches as $batch) {
                    foreach ($batch as $row) {
                        foreach ($row['gaps'] ?? [] as $reason) {
                            $gaps[] = ['file' => $file, 'line' => $row['line'], 'section' => $section, 'reason' => $reason];
                        }
                        unset($row['gaps']);
                        $rows[] = ['file' => $file, 'line' => $row['line']] + $row;
                    }
                }
            }
            $this->sortRows($rows);
            $staging[$section] = $rows;
        }
        $this->sortRows($gaps);
        $staging['gaps'] = $gaps;
        astFactsWrite($this->outputPath, $staging);

        return [];
    }
}
