<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/*
 * B1.1 TableOwnership (A5.2-7). A table in architecture/manifests/data-ownership.json whose owner_service is neither
 * runtime nor null, named from modules/<service>/<Module> PHP by a SQL relation or by DB::table() / query-builder
 * table|from|join, is a finding when that service is not an owner. Ledger rows disposition blocked / blocked:<reason>
 * (a5_1 stores the same mark as kind=blocked + blocked_by=residual_foreign_sql) exclude only their pinned literal (file, line, AST offset, table and SHA-256), not other SQL in that file. The baseline is the exact finding set and is shrink-only: more than 19 entries fails, and so does a
 * baseline that is not identical to the current set. A scan that loaded no tables or no PHP is an error, not a pass.
 */

it('flags a foreign owned table in a SQL string or DB::table() unless ledger-blocked and baseline-pinned', function (): void {
    expect((new TableOwnershipGate(base_path()))->problems())->toBe([]);
});

it('detects new foreign SQL in a blocked file and preserves only the registered place', function (): void {
    $root = sys_get_temp_dir().'/edufy-ownership-'.bin2hex(random_bytes(6));
    $path = 'modules/commerce/Billing/src/Blocked.php';
    mkdir($root.'/modules/commerce/Billing/src', 0700, true);
    mkdir($root.'/architecture/manifests', 0700, true);
    mkdir($root.'/architecture/ledger', 0700, true);
    $source = "<?php\nDB::table('ai_tasks')->get();\n";
    try {
        file_put_contents($root.'/'.$path, $source);
        file_put_contents($root.'/architecture/manifests/data-ownership.json', json_encode(['objects' => [
            ['kind' => 'table', 'name' => 'ai_tasks', 'owner_service' => 'ai'],
            ['kind' => 'table', 'name' => 'ai_agents', 'owner_service' => 'ai'],
        ]]));
        file_put_contents($root.'/architecture/ledger/table-ownership-baseline.json', json_encode(['entries' => []]));
        $pin = ['site' => $path.':2', 'table' => 'ai_tasks', 'offset' => strpos($source, "'ai_tasks'"), 'sha256' => hash('sha256', 'ai_tasks')];
        file_put_contents($root.'/architecture/ledger/hybrid-progress.json', json_encode([
            'id' => 'registered-history', 'kind' => 'blocked', 'consumer_service' => 'commerce', 'owner_service' => 'ai',
            'blocked_by' => ['residual_foreign_sql'], 'sites' => [$path.':2'], 'sql_sites' => [$pin],
        ]));
        expect((new TableOwnershipGate($root))->problems())->toBe([]);
        foreach (["DB::table('ai_agents')->get();", "DB::table('ai_tasks')->get();"] as $extra) {
            file_put_contents($root.'/'.$path, $source.$extra."\n");
            $table = str_contains($extra, 'ai_agents') ? 'ai_agents' : 'ai_tasks';
            expect((new TableOwnershipGate($root))->problems())->toBe(['not in baseline: '.$path.':'.$table]);
        }
        file_put_contents($root.'/'.$path, rtrim($source)." DB::table('ai_tasks')->get();\n");
        expect((new TableOwnershipGate($root))->problems())->toBe(['not in baseline: '.$path.':ai_tasks']);
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
});

final class TableOwnershipGate
{
    private const CAP = 19;

    /** @var list<string> */
    private const RELATION_METHODS = ['table', 'from', 'join', 'leftjoin', 'rightjoin', 'crossjoin'];

    public function __construct(private readonly string $root) {}

    /** @return list<string> */
    public function problems(): array
    {
        $findings = $this->findings();
        $baseline = $this->baselineEntries();
        $problems = [];
        if (count($baseline) > self::CAP) {
            $problems[] = 'baseline has '.count($baseline).' entries; cap is '.self::CAP.' (shrink-only, do not raise it)';
        }
        if (count($baseline) !== count(array_unique($baseline))) {
            $problems[] = 'baseline has duplicate entries';
        }
        if (count($findings) > self::CAP) {
            $problems[] = 'decisions_needed: '.count($findings).' non-blocked hits exceed cap '.self::CAP;
        }
        foreach (array_diff($findings, $baseline) as $hit) {
            $problems[] = 'not in baseline: '.$hit;
        }
        foreach (array_diff($baseline, $findings) as $extra) {
            $problems[] = 'baseline is larger than the code: '.$extra;
        }
        sort($problems);

        return $problems;
    }

    /** @return list<string> */
    private function findings(): array
    {
        $owners = $this->owners();
        $blocked = $this->blockedForeignSql();
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $hits = [];
        $phpFiles = 0;
        foreach (File::allFiles($this->root.'/modules') as $file) {
            $path = str_replace($this->root.'/', '', $file->getPathname());
            if ($file->getExtension() !== 'php' || preg_match('#^modules/([^/]+)/([^/]+)/#', $path, $module) !== 1) {
                continue;
            }
            $phpFiles++;
            $service = $module[1];
            $ast = $this->parse($parser, $path);
            foreach ($finder->findInstanceOf($ast, Node\Expr\StaticCall::class) as $call) {
                $table = $this->staticTable($call);
                if ($table !== null) {
                    $this->consider($hits, $owners, $blocked, $service, $path, $table, ($this->argument($call->args)?->getStartLine() ?? $call->getStartLine()), $this->argument($call->args) instanceof Node\Scalar\String_ ? $this->argument($call->args)->value : '', $this->argument($call->args)?->getStartFilePos() ?? -1);
                }
            }
            foreach ($finder->findInstanceOf($ast, Node\Expr\MethodCall::class) as $call) {
                $table = $this->methodTable($call);
                if ($table !== null) {
                    $this->consider($hits, $owners, $blocked, $service, $path, $table, ($this->argument($call->args)?->getStartLine() ?? $call->getStartLine()), $this->argument($call->args) instanceof Node\Scalar\String_ ? $this->argument($call->args)->value : '', $this->argument($call->args)?->getStartFilePos() ?? -1);
                }
            }
            foreach ($finder->findInstanceOf($ast, Node\Scalar\String_::class) as $literal) {
                if (! $this->isSql($literal->value)) {
                    continue;
                }
                foreach ($this->relations($literal->value) as $table) {
                    $this->consider($hits, $owners, $blocked, $service, $path, $table, $literal->getStartLine(), $literal->value, $literal->getStartFilePos());
                }
            }
        }
        if ($phpFiles === 0) {
            throw new RuntimeException('static-arch: no module php files (empty discovery is not a pass)');
        }
        $found = array_keys($hits);
        sort($found);

        return $found;
    }

    /**
     * @param  array<string, list<string>>  $owners
     * @param  array<string, array<string, array<string, true>>>  $blocked
     * @param  array<string, true>  $hits
     */
    private function consider(array &$hits, array $owners, array $blocked, string $service, string $path, string $table, int $line, string $literal, int $offset): void
    {
        $tableOwners = $owners[$table] ?? null;
        if ($tableOwners === null || in_array($service, $tableOwners, true)) {
            return;
        }
        foreach ($blocked[$path.':'.$line] ?? [] as $consumer => $ownerSet) {
            if ($consumer !== '*' && $consumer !== $service) {
                continue;
            }
            foreach ($tableOwners as $owner) {
                if (isset($ownerSet[$owner][$table][hash('sha256', $literal)][$offset])) {
                    return;
                }
            }
        }
        $hits[$path.':'.$table] = true;
    }

    /** @return array<string, list<string>> */
    private function owners(): array
    {
        $document = $this->readJson('architecture/manifests/data-ownership.json');
        $objects = $document['objects'] ?? null;
        if (! is_array($objects)) {
            throw new RuntimeException('static-arch: data-ownership.json has no objects (empty discovery is not a pass)');
        }
        $owners = [];
        foreach ($objects as $object) {
            if (! is_array($object) || ! in_array($object['kind'] ?? '', ['table', 'absent_table_reference'], true)) {
                continue;
            }
            $service = $object['owner_service'] ?? null;
            if (! is_string($service) || $service === '' || $service === 'runtime') {
                continue;
            }
            $name = $object['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            $set = [$service];
            // Catalog owner_service plus each target instance: a technical carrier is that service's own copy.
            foreach ($object['target_instances'] ?? [] as $instance) {
                if (is_array($instance) && is_string($instance['service'] ?? null) && $instance['service'] !== '') {
                    $set[] = $instance['service'];
                }
            }
            $owners[$name] = array_values(array_unique([...($owners[$name] ?? []), ...$set]));
        }
        if ($owners === []) {
            throw new RuntimeException('static-arch: data-ownership.json lists no owned tables (empty discovery is not a pass)');
        }

        return $owners;
    }

    /** @return array<string, array<string, array<string, true>>> */
    private function blockedForeignSql(): array
    {
        $blocked = [];
        $this->walkBlocked($this->readJson('architecture/ledger/hybrid-progress.json'), $blocked);

        return $blocked;
    }

    /** @param  array<string, array<string, array<string, true>>>  $blocked */
    private function walkBlocked(array $node, array &$blocked): void
    {
        $disposition = $node['disposition'] ?? null;
        $kind = $node['kind'] ?? null;
        $blockedBy = $node['blocked_by'] ?? [];
        $reason = (string) ($node['reason'] ?? '');
        $via = (string) ($node['via'] ?? '');
        $isBlocked = $kind === 'blocked'
            || (is_string($disposition) && ($disposition === 'blocked' || str_starts_with($disposition, 'blocked:')));
        $foreign = (is_array($blockedBy) && in_array('residual_foreign_sql', $blockedBy, true))
            || str_contains($reason, 'foreign table')
            || str_contains($reason, 'foreign SQL')
            || str_contains($via, 'foreign table')
            || str_contains($via, 'foreign SQL');
        if ($isBlocked && $foreign && is_string($node['owner_service'] ?? null)) {
            $consumer = is_string($node['consumer_service'] ?? null) ? $node['consumer_service'] : '*';
            foreach ($node['sql_sites'] ?? [] as $pin) {
                if (! is_array($pin) || preg_match('/:\\d+$/', $pin['site'] ?? '') !== 1
                    || ! is_string($pin['table'] ?? null) || ! is_string($pin['sha256'] ?? null) || ! is_int($pin['offset'] ?? null)) {
                    continue;
                }
                $blocked[$pin['site']][$consumer][$node['owner_service']][$pin['table']][$pin['sha256']][$pin['offset']] = true;
            }
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $this->walkBlocked($child, $blocked);
            }
        }
    }

    /** @return list<string> */
    private function baselineEntries(): array
    {
        $document = $this->readJson('architecture/ledger/table-ownership-baseline.json');
        $entries = $document['entries'] ?? null;
        if (! is_array($entries)) {
            throw new RuntimeException('static-arch: table-ownership-baseline.json has no entries list');
        }
        $baseline = [];
        foreach ($entries as $entry) {
            if (! is_string($entry) || preg_match('#^modules/[^:]+\.php:[A-Za-z_][A-Za-z0-9_]*$#', $entry) !== 1) {
                throw new RuntimeException('static-arch: table-ownership-baseline.json entry is not path:table');
            }
            $baseline[] = $entry;
        }
        sort($baseline);

        return $baseline;
    }

    /** @return array<mixed> */
    private function readJson(string $relative): array
    {
        $path = $this->root.'/'.$relative;
        if (! is_file($path)) {
            throw new RuntimeException("static-arch: {$relative} does not exist (empty discovery is not a pass)");
        }
        try {
            $decoded = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("static-arch: {$relative} is not JSON (empty discovery is not a pass)", 0, $e);
        }
        if (! is_array($decoded)) {
            throw new RuntimeException("static-arch: {$relative} is empty (empty discovery is not a pass)");
        }

        return $decoded;
    }

    /** @return list<Node\Stmt> */
    private function parse(Parser $parser, string $path): array
    {
        try {
            $ast = $parser->parse(File::get($this->root.'/'.$path));
        } catch (Error $e) {
            throw new RuntimeException("static-arch: cannot parse {$path}: {$e->getMessage()}", 0, $e);
        }
        if ($ast === null) {
            throw new RuntimeException("static-arch: cannot parse {$path} (empty discovery is not a pass)");
        }

        return (new NodeTraverser(new NameResolver))->traverse($ast);
    }

    private function staticTable(Node\Expr\StaticCall $call): ?string
    {
        if (! $call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== 'table') {
            return null;
        }
        $class = $call->class instanceof Node\Name ? $call->class->toString() : '';
        if ($class !== 'DB' && $class !== 'Illuminate\\Support\\Facades\\DB' && ! str_ends_with($class, '\\DB')) {
            return null;
        }

        return $this->bareTable($this->argument($call->args));
    }

    private function methodTable(Node\Expr\MethodCall $call): ?string
    {
        if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), self::RELATION_METHODS, true)) {
            return null;
        }

        return $this->bareTable($this->argument($call->args));
    }

    /** @param  array<Node\Arg>  $args */
    private function argument(array $args): ?Node
    {
        foreach ($args as $arg) {
            if ($arg->name instanceof Node\Identifier && $arg->name->toString() === 'table') {
                return $arg->value;
            }
        }

        return $args[0]->value ?? null;
    }

    private function bareTable(?Node $value): ?string
    {
        if (! $value instanceof Node\Scalar\String_) {
            return null;
        }
        $raw = trim($value->value);
        if (preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\s*\.\s*)?"?([A-Za-z_][A-Za-z0-9_]*)"?\s*(?:as\s+\S+)?$/i', $raw, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function isSql(string $sql): bool
    {
        return preg_match('/\b(?:select|insert|update|delete|alter|create|drop|truncate|with|merge|references)\b/i', $sql) === 1
            && preg_match('/\b(?:from|join|into|update|table|partition\s+of|truncate|references|regclass)\b/i', $sql) === 1;
    }

    /** @return list<string> */
    private function relations(string $sql): array
    {
        $names = [];
        if (preg_match_all('/(?<![A-Za-z0-9_])(?:\'|")([A-Za-z_][A-Za-z0-9_]*)(?:\'|")::regclass/i', $sql, $regclass) > 0) {
            foreach ($regclass[1] as $name) {
                $names[] = $name;
            }
        }
        $stripped = preg_replace('/\/\*.*?\*\//s', ' ', $sql) ?? $sql;
        $stripped = preg_replace('/--[^\n]*/', ' ', $stripped) ?? $stripped;
        $stripped = preg_replace("/'(?:''|[^'])*'/", "''", $stripped) ?? $stripped;
        $token = '((?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*)(?:\s*\.\s*(?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*))?)';
        foreach ([
            '/\b(?:from|join|into|update|table)\s+(?:only\s+)?'.$token.'/i',
            '/\bpartition\s+of\s+'.$token.'/i',
            '/\btruncate\s+(?:table\s+)?'.$token.'/i',
            '/\breferences\s+'.$token.'/i',
            '/\bcreate\s+(?:unique\s+)?index\s+\S+\s+on\s+'.$token.'/i',
        ] as $pattern) {
            if (preg_match_all($pattern, $stripped, $found) > 0) {
                foreach ($found[1] as $raw) {
                    $names[] = $this->bareSqlToken($raw);
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function bareSqlToken(string $token): string
    {
        $token = str_replace('"', '', trim($token));
        if (str_contains($token, '.')) {
            $token = trim(explode('.', $token, 2)[1]);
        }
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)/', $token, $matches) === 1) {
            return $matches[1];
        }

        return $token;
    }
}
