<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

/**
 * C1.1: Identity owns parent-student links (B2.1). Its parent_relationship_reader handlers are not implemented yet, so
 * the school binds explicit CapabilityUnavailable adapters in production; school module tests script the owner here
 * and bind the scripted reader to every school module port in the app under test (component result).
 */
final class ParentLinks
{
    /** Each module's ParentRelationshipReader port => its scripted reader (tests/Support of that module). */
    private const PORTS = [
        'Contingent\\Application\\Ports\\Identity\\ParentRelationshipReader' => 'Contingent\\Tests\\Support\\ScriptedParentRelationships',
        'Journal\\Application\\Ports\\Identity\\ParentRelationshipReader' => 'Journal\\Tests\\Support\\ScriptedParentRelationships',
        'Analytics\\Application\\Ports\\Identity\\ParentRelationshipReader' => 'Analytics\\Tests\\Support\\ScriptedParentRelationships',
    ];

    /** @var list<array{parent_id: string, student_id: string}> */
    private array $links = [];

    public static function current(): self
    {
        if (! app()->bound(self::class)) {
            $store = new self;
            app()->instance(self::class, $store);
            foreach (self::PORTS as $port => $scripted) {
                if (interface_exists($port) && class_exists($scripted)) {
                    app()->instance($port, new $scripted($store));
                }
            }
        }

        return app(self::class);
    }

    /** Replaces Identity\Domain\Models\ParentLink::factory()->create(['parent_id' => …, 'student_id' => …]). */
    public static function link(string $parentId, string $studentId): void
    {
        $store = self::current();
        $store->links[] = ['parent_id' => $parentId, 'student_id' => $studentId];
    }

    public static function unlink(string $parentId, string $studentId): void
    {
        $store = self::current();
        $store->links = array_values(array_filter($store->links, static fn (array $l): bool => ! ($l['parent_id'] === $parentId && $l['student_id'] === $studentId)));
    }

    /** @return list<array{parent_id: string, student_id: string}> */
    public function all(): array
    {
        return $this->links;
    }
}
