<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

it('permits club membership writes only through ClubMembershipWriter', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];
    foreach (File::allFiles(base_path('Modules')) as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/')) {
            continue;
        }
        $traverser = new NodeTraverser(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(File::get($file->getPathname())));
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassMethod::class) as $method) {
            if ($path === 'modules/academy/Clubs/src/Application/Membership/ClubMembershipWriter.php' && in_array($method->name->toString(), ['requestAction', 'transitionAction', 'recordParentApproval'], true)) {
                continue;
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Expr::class) as $call) {
                if (! $call instanceof Node\Expr\MethodCall && ! $call instanceof Node\Expr\StaticCall) {
                    continue;
                }
                if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                    continue;
                }
                $root = $call;
                while ($root instanceof Node\Expr\MethodCall) {
                    $root = $root->var;
                }
                if (! $root instanceof Node\Expr\StaticCall || ! $root->class instanceof Node\Name) {
                    continue;
                }
                $model = $root->class->toString() === 'Clubs\\Domain\\Models\\ClubMember';
                $table = $root->name instanceof Node\Identifier && $root->name->toString() === 'table' && isset($root->args[0]) && $root->args[0]->value instanceof Node\Scalar\String_ && $root->args[0]->value->value === 'org_club_members';
                if ($model || $table) {
                    $violations[] = $path.':'.$call->getStartLine();
                }
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Scalar\String_::class) as $literal) {
                if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?org_club_members/i', $literal->value)) {
                    $violations[] = $path.':'.$literal->getStartLine();
                }
            }
        }
    }
    expect($violations)->toBe([]);
});

it('permits enrollment creation only in the Action of the named activation edge', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];
    foreach (File::allFiles(base_path('Modules')) as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/')) {
            continue;
        }
        $traverser = new NodeTraverser(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(File::get($file->getPathname())));
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassMethod::class) as $method) {
            if ($path === 'modules/school/Contingent/src/Application/Enrollment/ActivateEnrollment.php' && $method->name->toString() === 'persist') {
                continue;
            }
            if ($path === 'modules/school/Contingent/src/Application/Enrollment/EnrollmentWriter.php' && in_array($method->name->toString(), ['closeSchoolEpisode', 'openSchoolEpisode', 'markSchoolStatus', 'closeClassEnrollment', 'openClassEnrollment', 'openLeaveEpisode', 'extendLeaveEpisode', 'closeLeaveEpisode', 'changeEducationForm'], true)) {
                continue;
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Expr::class) as $call) {
                if (! $call instanceof Node\Expr\MethodCall && ! $call instanceof Node\Expr\StaticCall) {
                    continue;
                }
                if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['persist', 'create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                    continue;
                }
                if (strtolower($call->name->toString()) === 'persist') {
                    if ($path !== 'modules/school/Contingent/src/Domain/Fsm/EnrollmentMachine.php' || $method->name->toString() !== 'transition') {
                        $violations[] = $path.':'.$call->getStartLine();
                    }

                    continue;
                }
                $root = $call;
                while ($root instanceof Node\Expr\MethodCall) {
                    $root = $root->var;
                }
                if (! $root instanceof Node\Expr\StaticCall || ! $root->class instanceof Node\Name) {
                    continue;
                }
                $model = in_array($root->class->toString(), ['Contingent\Domain\Models\SchoolEnrollment', 'Contingent\Domain\Models\StudentEnrollment', 'Contingent\Domain\Models\EnrollmentLeave'], true);
                $table = $root->name instanceof Node\Identifier && $root->name->toString() === 'table' && isset($root->args[0]) && $root->args[0]->value instanceof Node\Scalar\String_ && in_array($root->args[0]->value->value, ['idt_school_enrollments', 'idt_student_enrollments'], true);
                if ($model || $table) {
                    $violations[] = $path.':'.$call->getStartLine();
                }
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Scalar\String_::class) as $literal) {
                if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?idt_(?:school|student)_enrollments/i', $literal->value)) {
                    $violations[] = $path.':'.$literal->getStartLine();
                }
            }
        }
    }
    expect($violations)->toBe([]);
});

it('permits enrollment request writes only through ShowcaseWriter', function (): void {
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];
    foreach (File::allFiles(base_path('Modules')) as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if ($file->getExtension() !== 'php' || ! str_contains($path, '/src/')) {
            continue;
        }
        $traverser = new NodeTraverser(new NameResolver);
        $nodes = $traverser->traverse($parser->parse(File::get($file->getPathname())));
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassMethod::class) as $method) {
            if ($path === 'modules/public/Showcase/src/Application/ShowcaseWriter.php' && in_array($method->name->toString(), ['requestAction', 'registerAction', 'transitionAction', 'finalizeActivation'], true)) {
                continue;
            }
            if ($path === 'modules/public/Showcase/src/Infrastructure/Erasure/ShowcaseErasureHandler.php' && $method->name->toString() === 'erase') {
                continue;
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Expr::class) as $call) {
                if (! $call instanceof Node\Expr\MethodCall && ! $call instanceof Node\Expr\StaticCall) {
                    continue;
                }
                if (! $call->name instanceof Node\Identifier || ! in_array(strtolower($call->name->toString()), ['create', 'forcecreate', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'update', 'delete', 'destroy', 'save'], true)) {
                    continue;
                }
                $root = $call;
                while ($root instanceof Node\Expr\MethodCall) {
                    $root = $root->var;
                }
                if (! $root instanceof Node\Expr\StaticCall || ! $root->class instanceof Node\Name) {
                    continue;
                }
                $model = $root->class->toString() === 'Showcase\\Domain\\Models\\EnrollmentRequest';
                $table = $root->name instanceof Node\Identifier && $root->name->toString() === 'table' && isset($root->args[0]) && $root->args[0]->value instanceof Node\Scalar\String_ && $root->args[0]->value->value === 'pub_enrollment_requests';
                if ($model || $table) {
                    $violations[] = $path.':'.$call->getStartLine();
                }
            }
            foreach ($finder->findInstanceOf($method->stmts ?? [], Node\Scalar\String_::class) as $literal) {
                if (preg_match('/^\s*(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+"?pub_enrollment_requests/i', $literal->value)) {
                    $violations[] = $path.':'.$literal->getStartLine();
                }
            }
        }
    }
    expect($violations)->toBe([]);
});
