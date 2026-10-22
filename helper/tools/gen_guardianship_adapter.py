#!/usr/bin/env python3
"""Generate <Module>\\Infrastructure\\Clients\\Identity\\HttpParentRelationshipReader over identity.guardianship.read
for the used methods only, prune the port to those methods (recipe consumer-adapter: methods without call sites go).
usage: gen_guardianship_adapter.py <service> <Module> <method>[,<method>...]
"""
import sys, re
svc, mod, methods = sys.argv[1], sys.argv[2], sys.argv[3].split(',')
root = f'modules/{svc}/{mod}/src'
BODIES = {
 'childrenAmong': '''    public function childrenAmong(string $parentId, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $children = [];
        foreach ($this->links($parentId, $studentIds) as [, $studentId]) {
            $children[$studentId] = true;
        }

        return array_keys($children);
    }
''',
 'parentsForStudents': '''    public function parentsForStudents(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $parents = [];
        foreach ($this->links(null, $studentIds) as [$parentId, $studentId]) {
            $parents[$studentId][] = $parentId;
        }

        return $parents;
    }
''',
 'studentIdsForParent': '''    public function studentIdsForParent(string $parentId): array
    {
        return array_values(array_unique(array_map(static fn (array $link): string => $link[1], $this->links($parentId, []))));
    }
''',
 'linksParentToStudent': '''    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        return $this->links($parentId, [$studentId]) !== [];
    }
''',
}
SIGS = {
 'childrenAmong': r"    /\*\*\n     \* @param  list<string>  \$studentIds\n     \* @return list<string>\n     \*/\n    public function childrenAmong\([^\n]*\n",
 'parentsForStudents': r"    /\*\*\n     \* @param  list<string>  \$studentIds\n     \* @return array<string, list<string>>[^\n]*\n     \*/\n    public function parentsForStudents\([^\n]*\n",
 'studentIdsForParent': r"    /\*\* @return list<string> \*/\n    public function studentIdsForParent\([^\n]*\n",
 'linksParentToStudent': r"    public function linksParentToStudent\([^\n]*\n",
}
php = f'''<?php

declare(strict_types=1);

namespace {mod}\\Infrastructure\\Clients\\Identity;

use Closure;
use Edufy\\Runtime\\CapabilityUnavailable;
use Edufy\\Wire\\Client\\CallContext;
use Edufy\\Wire\\Client\\WireClient;
use {mod}\\Application\\Ports\\Identity\\ParentRelationshipReader;

/**
 * Parent links are identity-owned facts (identity.guardianship.read, ids only). Student batches of 200; an unanswered
 * or malformed read fails closed with CapabilityUnavailable naming the owner (no access is granted on doubt).
 */
final readonly class HttpParentRelationshipReader implements ParentRelationshipReader
{{
    private const int BATCH = 200;

    /** @param Closure(string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {{}}

''' + '\n'.join(BODIES[m] for m in methods) + f'''
    /**
     * @param  list<string>  $studentIds
     * @return list<array{{0: string, 1: string}}> [parent_id, student_id]
     */
    private function links(?string $parentId, array $studentIds): array
    {{
        $links = [];
        foreach ($studentIds === [] ? [[]] : array_chunk(array_values(array_unique($studentIds)), self::BATCH) as $batch) {{
            $result = $this->client->call('identity.guardianship.read', ['parent_id' => $parentId, 'student_ids' => $batch], ($this->context)('guardianship.read'));
            $rows = $result->data['result']['links'] ?? null;
            if (! $result->ok() || $result->pending() || ! is_array($rows)) {{
                throw $this->unavailable(($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
            }}
            foreach ($rows as $row) {{
                if (! is_array($row) || ! is_string($row['parent_id'] ?? null) || ! is_string($row['student_id'] ?? null)
                    || ($parentId !== null && $row['parent_id'] !== $parentId) || ($batch !== [] && ! in_array($row['student_id'], $batch, true))) {{
                    throw $this->unavailable('contract_violation');
                }}
                $links[] = [$row['parent_id'], $row['student_id']];
            }}
        }}

        return $links;
    }}

    private function unavailable(string $reason): CapabilityUnavailable
    {{
        return new CapabilityUnavailable('{svc}.identity.guardianship.read', 'identity', 'wire:'.$reason);
    }}
}}
'''
open(f'{root}/Infrastructure/Clients/Identity/HttpParentRelationshipReader.php', 'w').write(php)
p = f'{root}/Application/Ports/Identity/ParentRelationshipReader.php'
s = open(p).read()
for m, sig in SIGS.items():
    if m not in methods:
        s, n = re.subn(sig + r"\n?", '', s)
        assert n == 1, f'port method {m} not found in {p}'
s = re.sub(r"\n\n}\n$", "\n}\n", s)
open(p, 'w').write(s)
