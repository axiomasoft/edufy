<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Events;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Support\ModulePath;
use Edufy\Outbox\LocalEventRegistry as EventRegistryReader;
use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Архитектурная проверка в обязательном P1.5 suite: история из Git, coverage всего src. */
final class EventRegistryIntegrityTest extends TestCase
{
    public function test_compiles_product_declarations_against_committed_history_and_covers_all_event_classes(): void
    {
        $map = file_get_contents(base_path('docs/03_Dev/design/19_MODULE_MAP.md'));
        preg_match('/```json\s*(\{.*?\})\s*```/s', $map, $matches);
        $modules = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)['modules'];
        $baseline = getenv('EVENT_REGISTRY_BASE') ?: 'HEAD';
        $committed = $this->declarationsAt($baseline);
        $parent = new Process(['git', '-c', 'safe.directory='.base_path(), 'rev-parse', $baseline.'^'], base_path());
        $parent->run();
        if ($parent->isSuccessful()) {
            EventRegistryReader::validateHistory(
                events: array_merge(...array_column($committed, 'events')),
                previous: array_merge(...array_column($this->declarationsAt(trim($parent->getOutput())), 'events')),
                phases: array_map(static fn (array $document): mixed => $document['phase'] ?? null, $committed),
            );
        }
        $previous = array_merge(...array_column($committed, 'events'));
        $documents = [];
        foreach ($modules as $module) {
            $path = ModulePath::resolve(base_path(), $module['name'].'/resources/events-registry.json');
            if (is_file($path)) {
                $documents[$module['name']] = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            }
        }
        $registry = new EventRegistryReader(container: $this->app, documents: $documents, modules: $modules, previous: $previous);
        $registered = array_column($registry->all(), 'class');
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        foreach (glob(base_path('modules/*/*/src')) as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $traverser = new NodeTraverser(new NameResolver);
                $nodes = $traverser->traverse($parser->parse(file_get_contents($file->getPathname())));
                foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $class) {
                    if ($class->isAbstract() || $class->name === null) {
                        continue;
                    }
                    $name = $class->namespacedName->toString();
                    if (is_subclass_of($name, DomainEvent::class)) {
                        self::assertContains($name, $registered, 'Uncovered event: '.$name);
                    }
                }
            }
        }
        self::assertCount(21, $modules);
    }

    public function test_aicore_task_completed_routes_to_analytics_digest_subscriber(): void
    {
        $path = base_path('modules/ai/AiCore/resources/events-registry.json');
        $document = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $completed = null;
        foreach ($document['events'] as $event) {
            if (($event['name'] ?? null) === 'aicore.task.completed') {
                $completed = $event;
                break;
            }
        }
        self::assertNotNull($completed);
        self::assertContains('analytics.digest_project', $completed['subscribers'] ?? []);

        $analyticsPath = base_path('modules/school/Analytics/resources/events-registry.json');
        $analytics = json_decode(file_get_contents($analyticsPath), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            'Analytics\\Application\\Digest\\DigestSubscriber',
            $analytics['handlers']['analytics.digest_project'] ?? null,
        );
    }

    private function declarationsAt(string $reference): array
    {
        $tree = new Process(['git', '-c', 'safe.directory='.base_path(), 'ls-tree', '-r', '--name-only', $reference, 'Modules', 'modules'], base_path());
        $tree->mustRun();
        $documents = [];
        foreach (explode("\n", trim($tree->getOutput())) as $path) {
            if (! preg_match('#^(?:Modules|modules/[^/]+)/([^/]+)/resources/events-registry\.json$#', $path, $matches)) {
                continue;
            }
            $show = new Process(['git', '-c', 'safe.directory='.base_path(), 'show', $reference.':'.$path], base_path());
            $show->mustRun();
            $documents[$matches[1]] = json_decode($show->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $documents;
    }
}
