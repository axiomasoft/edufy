<?php

declare(strict_types=1);

use EdufyTools\StaticArch\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * One parse of module src feeds the three write-path rules. Allowlists stay per rule;
 * repeating the walk would not visit a different file set.
 *
 * @return array{club: list<string>, enrollment: list<string>, showcase: list<string>}
 */
function moduleWritePathViolations(): array
{
    static $root = null;
    static $violations = null;
    $current = base_path();
    if ($violations !== null && $root === $current) {
        return $violations;
    }

    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $club = [];
    $enrollment = [];
    $showcase = [];
    foreach (File::allFiles($current.'/modules') as $file) {
        $path = str_replace($current.'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/')) {
            continue;
        }
        $traverser = new NodeTraverser(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(File::get($file->getPathname())));
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassMethod::class) as $method) {
            $calls = [];
            $literals = [];
            $finder->find($method->stmts ?? [], static function (Node $node) use (&$calls, &$literals): bool {
                if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) {
                    $calls[] = $node;
                }
                if ($node instanceof Node\Scalar\String_) {
                    $literals[] = $node;
                }

                return false;
            });
            if ($path !== 'modules/school/Clubs/src/Application/Membership/ClubMembershipWriter.php' || ! in_array($method->name->toString(), ['requestAction', 'transitionAction', 'recordParentApproval'], true)) {
                foreach ($calls as $call) {
                    if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                        continue;
                    }
                    $rooted = $call;
                    while ($rooted instanceof Node\Expr\MethodCall) {
                        $rooted = $rooted->var;
                    }
                    if (! $rooted instanceof Node\Expr\StaticCall || ! $rooted->class instanceof Node\Name) {
                        continue;
                    }
                    $model = $rooted->class->toString() === 'Clubs\\Domain\\Models\\ClubMember';
                    $table = $rooted->name instanceof Node\Identifier && $rooted->name->toString() === 'table' && isset($rooted->args[0]) && $rooted->args[0]->value instanceof Node\Scalar\String_ && $rooted->args[0]->value->value === 'org_club_members';
                    if ($model || $table) {
                        $club[] = $path.':'.$call->getStartLine();
                    }
                }
                foreach ($literals as $literal) {
                    if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?org_club_members/i', $literal->value)) {
                        $club[] = $path.':'.$literal->getStartLine();
                    }
                }
            }
            if (($path !== 'modules/school/Contingent/src/Application/Enrollment/ActivateEnrollment.php' || $method->name->toString() !== 'persistEnrollment')
                && ($path !== 'modules/school/Contingent/src/Application/Enrollment/EnrollmentWriter.php' || ! in_array($method->name->toString(), ['closeSchoolEpisode', 'openSchoolEpisode', 'markSchoolStatus', 'closeClassEnrollment', 'openClassEnrollment', 'openLeaveEpisode', 'extendLeaveEpisode', 'closeLeaveEpisode', 'changeEducationForm'], true))) {
                foreach ($calls as $call) {
                    if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['persistenrollment', 'create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                        continue;
                    }
                    if (strtolower($call->name->toString()) === 'persistenrollment') {
                        if ($path !== 'modules/school/Contingent/src/Domain/Fsm/EnrollmentMachine.php' || $method->name->toString() !== 'transition') {
                            $enrollment[] = $path.':'.$call->getStartLine();
                        }

                        continue;
                    }
                    $rooted = $call;
                    while ($rooted instanceof Node\Expr\MethodCall) {
                        $rooted = $rooted->var;
                    }
                    if (! $rooted instanceof Node\Expr\StaticCall || ! $rooted->class instanceof Node\Name) {
                        continue;
                    }
                    $model = in_array($rooted->class->toString(), ['Contingent\Domain\Models\SchoolEnrollment', 'Contingent\Domain\Models\StudentEnrollment', 'Contingent\Domain\Models\EnrollmentLeave'], true);
                    $table = $rooted->name instanceof Node\Identifier && $rooted->name->toString() === 'table' && isset($rooted->args[0]) && $rooted->args[0]->value instanceof Node\Scalar\String_ && in_array($rooted->args[0]->value->value, ['idt_school_enrollments', 'idt_student_enrollments'], true);
                    if ($model || $table) {
                        $enrollment[] = $path.':'.$call->getStartLine();
                    }
                }
                foreach ($literals as $literal) {
                    if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?idt_(?:school|student)_enrollments/i', $literal->value)) {
                        $enrollment[] = $path.':'.$literal->getStartLine();
                    }
                }
            }
            if (($path !== 'modules/public/Showcase/src/Application/ShowcaseWriter.php' || ! in_array($method->name->toString(), ['requestAction', 'registerAction', 'transitionAction', 'finalizeActivation'], true))
                && ($path !== 'modules/public/Showcase/src/Infrastructure/Erasure/ShowcaseErasureHandler.php' || $method->name->toString() !== 'erase')) {
                foreach ($calls as $call) {
                    if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                        continue;
                    }
                    $rooted = $call;
                    while ($rooted instanceof Node\Expr\MethodCall) {
                        $rooted = $rooted->var;
                    }
                    if (! $rooted instanceof Node\Expr\StaticCall || ! $rooted->class instanceof Node\Name) {
                        continue;
                    }
                    $model = $rooted->class->toString() === 'Showcase\\Domain\\Models\\EnrollmentRequest';
                    $table = $rooted->name instanceof Node\Identifier && $rooted->name->toString() === 'table' && isset($rooted->args[0]) && $rooted->args[0]->value instanceof Node\Scalar\String_ && $rooted->args[0]->value->value === 'pub_enrollment_requests';
                    if ($model || $table) {
                        $showcase[] = $path.':'.$call->getStartLine();
                    }
                }
                foreach ($literals as $literal) {
                    if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?pub_enrollment_requests/i', $literal->value)) {
                        $showcase[] = $path.':'.$literal->getStartLine();
                    }
                }
            }
        }
    }

    $root = $current;

    return $violations = ['club' => $club, 'enrollment' => $enrollment, 'showcase' => $showcase];
}

it('permits club membership writes only through ClubMembershipWriter', function (): void {
    expect(moduleWritePathViolations()['club'])->toBe([]);
});

it('permits enrollment creation only in the Action of the named activation edge', function (): void {
    expect(moduleWritePathViolations()['enrollment'])->toBe([]);
});

it('permits enrollment request writes only through ShowcaseWriter', function (): void {
    expect(moduleWritePathViolations()['showcase'])->toBe([]);
});
