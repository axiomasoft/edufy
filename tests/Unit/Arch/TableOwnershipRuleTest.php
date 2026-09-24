<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use Tests\Arch\Rules\ModelTableNames;
use Tests\Arch\Rules\OwnershipDecision;
use Tests\Arch\Rules\OwnershipWrite;
use Tests\Arch\Rules\ProvableTableName;
use Tests\Arch\Rules\SqlTableReference;
use Tests\Arch\Rules\TableOwnershipResolver;
use Tests\Arch\Rules\TableTarget;

it('resolves exact names, prefixes, exclusions, aliases, and ambiguity', function (): void {
    $resolver = TableOwnershipResolver::forProjectMap();

    expect($resolver->tableAccessViolation('Journal', 'jrn_marks'))->toBeNull()
        ->and($resolver->tableAccessViolation('Timetable', 'sch_periods'))->toBeNull()
        ->and($resolver->tableAccessViolation('Contingent', 'idt_school_enrollments as episode'))->toBeNull()
        ->and($resolver->ownerOfTable('idt_student_transfers as transfer'))->toBe('Contingent')
        ->and($resolver->tableAccessViolation('SchoolOrg', 'org_clubs'))->toContain('not owned')
        ->and($resolver->tableAccessViolation('Clubs', 'org_clubs'))->toBeNull()
        ->and($resolver->tableAccessViolation('Contingent', 'idt_parent_links'))->toContain('Identity');
});

it('classifies statement SQL as read, write, or non-table', function (): void {
    expect(SqlTableReference::statementAccess('SELECT id FROM users'))->toBe(['access' => 'read', 'tables' => []])
        ->and(SqlTableReference::statementAccess('ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_kind_domain CHECK (1 = 1)'))
        ->toBe(['access' => 'write', 'tables' => ['jrn_marks']])
        ->and(SqlTableReference::statementAccess('CREATE SEQUENCE set_value_revisions START WITH 2'))
        ->toBe(['access' => 'none', 'tables' => []])
        ->and(SqlTableReference::statementAccess('CREATE EXTENSION IF NOT EXISTS btree_gist'))
        ->toBe(['access' => 'none', 'tables' => []])
        ->and(SqlTableReference::statementAccess('CREATE INDEX sch_tte_substitution_idx ON sch_timetable_entries (id)'))
        ->toBe(['access' => 'write', 'tables' => ['sch_timetable_entries']])
        ->and(SqlTableReference::statementAccess('CREATE OR REPLACE FUNCTION bil_credit_entries_append_only() RETURNS trigger AS $$ BEGIN END; $$'))
        ->toBe(['access' => 'none', 'tables' => []])
        ->and(SqlTableReference::statementAccess('CREATE TRIGGER t BEFORE UPDATE OR DELETE ON bil_credit_entries FOR EACH ROW EXECUTE FUNCTION f()'))
        ->toBe(['access' => 'write', 'tables' => ['bil_credit_entries']])
        ->and(SqlTableReference::statementAccess('MERGE INTO ONLY "public"."idt_school_enrollments" e USING (VALUES (1)) s(id) ON e.id=s.id WHEN MATCHED THEN UPDATE SET status = 1'))
        ->toBe(['access' => 'write', 'tables' => ['idt_school_enrollments']])
        ->and(SqlTableReference::statementAccess('DROP INDEX jrn_marks_terminal_slot_uniq'))
        ->toBe(['access' => 'none', 'tables' => []])
        ->and(SqlTableReference::isSystemRelation('information_schema.tables as tables'))->toBeTrue();
});

it('proves constant helpers and keeps unknown names dynamic', function (): void {
    $owned = writeTargets(<<<'PHP'
<?php
use Clubs\Domain\Models\Club;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OwnershipProbe
{
    public function literal(): void
    {
        Schema::create((new Club)->getTable(), function (): void {});
    }

    public function helper(): void
    {
        Schema::create($this->table(), function (): void {});
    }

    public function assigned(): void
    {
        $table = (new Club)->getTable();
        Schema::dropIfExists($table);
    }

    public function dynamic(): void
    {
        Schema::create($_GET['table'], function (): void {});
    }

    public function mixedSql(): void
    {
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT c CHECK (kind IN ({$this->values()}))");
    }

    public function extension(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
    }

    private function table(): string
    {
        return (new Club)->getTable();
    }

    private function values(): string
    {
        return implode(',', ['a']);
    }
}
PHP);

    expect(targetNames($owned['literal']))->toBe(['org_clubs'])
        ->and(targetNames($owned['helper']))->toBe(['org_clubs'])
        ->and(targetNames($owned['assigned']))->toBe(['org_clubs'])
        ->and(targetNames($owned['mixedSql']))->toBe(['org_clubs'])
        ->and($owned['extension'])->toBe([])
        ->and($owned['dynamic'][0]->kind)->toBe('dynamic');
});

it('flags foreign writes and ignores owned writes, aliases, and reads', function (): void {
    $nodes = writeTargets(<<<'PHP'
<?php
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

class OwnershipProbe
{
    public function ownedWrite(): void
    {
        DB::table('jrn_marks')->insert([]);
    }

    public function aliasWrite(): void
    {
        DB::table('idt_school_enrollments as episode')->insert([]);
    }

    public function foreignRead(): void
    {
        DB::table('users')->where('id', 'x')->first();
    }

    public function foreignWrite(): void
    {
        DB::table('users')->insert([]);
    }

    public function foreignModel(): void
    {
        School::factory()->create();
    }

    public function ownedSql(): void
    {
        DB::statement('ALTER TABLE jrn_marks ADD CONSTRAINT jrn_marks_kind_domain CHECK (1 = 1)');
    }

    public function foreignDdl(): void
    {
        Schema::create('idt_parent_links', function (): void {});
    }

    public function sequence(): void
    {
        DB::statement('CREATE SEQUENCE set_value_revisions START WITH 2');
    }

    public function advisory(): void
    {
        DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['timetable']);
    }
}
PHP);
    $decision = new OwnershipDecision(TableOwnershipResolver::forProjectMap());

    expect($decision->error('Journal', $nodes['ownedWrite'][0]))->toBeNull()
        ->and($decision->error('Contingent', $nodes['aliasWrite'][0]))->toBeNull()
        ->and($nodes['foreignRead'])->toBe([])
        ->and($decision->error('Journal', $nodes['foreignWrite'][0])['identifier'] ?? null)->toBe('edufy.tableOwnership.foreign')
        ->and($decision->error('Identity', $nodes['foreignModel'][0])['message'] ?? null)->toContain('org_schools')
        ->and($decision->error('Journal', $nodes['ownedSql'][0]))->toBeNull()
        ->and($decision->error('Contingent', $nodes['foreignDdl'][0])['identifier'] ?? null)->toBe('edufy.tableOwnership.foreign')
        ->and($nodes['sequence'])->toBe([])
        ->and($nodes['advisory'])->toBe([])
        ->and($decision->error('Journal', TableTarget::dynamic())['identifier'] ?? null)->toBe('edufy.tableOwnership.dynamic');
});

it('rejects a fixture foreign write but permits an owner migration to add a foreign key', function (): void {
    $foreign = writeTargets(ownershipFixture('table-ownership-foreign-write.php'));
    $ownerFk = writeTargets(ownershipFixture('table-ownership-owner-fk.php'));
    $decision = new OwnershipDecision(TableOwnershipResolver::forProjectMap());

    expect($decision->error('Journal', $foreign['foreignWrite'][0])['identifier'] ?? null)
        ->toBe('edufy.tableOwnership.foreign')
        ->and($decision->error('Journal', $ownerFk['ownerForeignKey'][0]))
        ->toBeNull();
});

function ownershipFixture(string $file): string
{
    $source = file_get_contents(__DIR__.'/../../Fixtures/Arch/'.$file);

    if ($source === false) {
        throw new RuntimeException("Cannot read fixture {$file}");
    }

    return $source;
}

/**
 * @return array<string, list<TableTarget>>
 */
function writeTargets(string $code): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $ast = $parser->parse($code);
    $traverser = new NodeTraverser;
    $traverser->addVisitor(new NameResolver);
    $traverser->addVisitor(new ParentConnectingVisitor);
    $ast = $traverser->traverse($ast);
    $writes = new OwnershipWrite(new ProvableTableName(new ModelTableNames));
    $found = [];

    $walk = function (array $nodes) use (&$walk, $writes, &$found): void {
        foreach ($nodes as $node) {
            if (! $node instanceof Node) {
                continue;
            }

            if ($node instanceof ClassMethod) {
                $targets = [];

                foreach ($node->stmts ?? [] as $statement) {
                    if (! $statement instanceof Expression || ! $statement->expr instanceof Expr) {
                        continue;
                    }

                    $these = $writes->targets($statement->expr);

                    if ($these !== []) {
                        $targets = $these;
                    }
                }

                $found[$node->name->toString()] = $targets;
            }

            foreach ($node->getSubNodeNames() as $subName) {
                $value = $node->$subName;

                if ($value instanceof Node) {
                    $walk([$value]);
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        }
    };

    $walk($ast);

    return $found;
}

/**
 * @param  list<TableTarget>  $targets
 * @return list<string>
 */
function targetNames(array $targets): array
{
    return array_map(static fn (TableTarget $target): string => $target->name ?? '', $targets);
}
