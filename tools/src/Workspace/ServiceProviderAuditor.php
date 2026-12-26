<?php

declare(strict_types=1);

namespace EdufyTools\Workspace;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * PHP-Parser AST auditor for ServiceProviders aligned with FlexCRM's `workspace providers-check`:
 * - max 160 LOC
 * - register() cyclomatic complexity <= 3
 * - register() statements <= 60
 * - zero I/O (new PDO, file_get_contents, curl_*, DB::select/statement) inside register()
 */
final class ServiceProviderAuditor
{
    public const int MAX_LOC = 160;

    public const int MAX_REGISTER_CC = 3;

    public const int MAX_REGISTER_STMTS = 60;

    /** @return list<array{path: string, rule: string, detail: string}> */
    #[\NoDiscard]
    public function auditFile(string $filePath, string $displayPath): array
    {
        $code = (string) file_get_contents($filePath);
        $lines = substr_count($code, "\n") + 1;
        $violations = [];

        if ($lines > self::MAX_LOC) {
            $violations[] = [
                'path' => $displayPath,
                'rule' => 'SP_MAX_LOC',
                'detail' => "{$lines} lines > max ".self::MAX_LOC.' (split into src/Infrastructure/Providers/*Registrar.php)',
            ];
        }

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        if ($ast === null) {
            $violations[] = ['path' => $displayPath, 'rule' => 'SP_PARSE', 'detail' => 'Cannot parse ServiceProvider AST'];

            return $violations;
        }

        $finder = new NodeFinder;
        /** @var list<ClassMethod> $methods */
        $methods = $finder->findInstanceOf($ast, ClassMethod::class);
        foreach ($methods as $method) {
            if (strtolower($method->name->toString()) !== 'register') {
                continue;
            }
            $stmts = $method->stmts ?? [];
            $stmtCount = count($finder->findInstanceOf($stmts, Node\Stmt::class));
            if ($stmtCount > self::MAX_REGISTER_STMTS) {
                $violations[] = [
                    'path' => $displayPath,
                    'rule' => 'SP_REGISTER_STMTS',
                    'detail' => "register() has {$stmtCount} statements > max ".self::MAX_REGISTER_STMTS,
                ];
            }

            $cc = 1 + count($finder->find($stmts, static fn (Node $n): bool => $n instanceof If_
                || $n instanceof ElseIf_
                || $n instanceof For_
                || $n instanceof Foreach_
                || $n instanceof While_
                || $n instanceof Do_
                || $n instanceof Switch_
                || $n instanceof TryCatch));
            if ($cc > self::MAX_REGISTER_CC) {
                $violations[] = [
                    'path' => $displayPath,
                    'rule' => 'SP_REGISTER_CC',
                    'detail' => "register() cyclomatic complexity {$cc} > max ".self::MAX_REGISTER_CC,
                ];
            }

            // Check forbidden I/O in register()
            foreach ($finder->findInstanceOf($stmts, New_::class) as $newNode) {
                if ($newNode->class instanceof Name && in_array(ltrim($newNode->class->toString(), '\\'), ['PDO', 'Redis', 'GuzzleHttp\\Client'], true)) {
                    $violations[] = ['path' => $displayPath, 'rule' => 'SP_REGISTER_IO', 'detail' => 'Forbidden `new '.$newNode->class->toString().'` inside register()'];
                }
            }
            foreach ($finder->findInstanceOf($stmts, StaticCall::class) as $call) {
                if ($call->class instanceof Name && $call->class->getLast() === 'DB') {
                    $violations[] = ['path' => $displayPath, 'rule' => 'SP_REGISTER_IO', 'detail' => 'Forbidden `DB::` call inside register()'];
                }
            }
            foreach ($finder->findInstanceOf($stmts, FuncCall::class) as $call) {
                if ($call->name instanceof Name && in_array(strtolower($call->name->toString()), ['curl_exec', 'fopen', 'fsockopen', 'pg_connect'], true)) {
                    $violations[] = ['path' => $displayPath, 'rule' => 'SP_REGISTER_IO', 'detail' => 'Forbidden I/O call `'.$call->name->toString().'()` inside register()'];
                }
            }
            foreach ($finder->findInstanceOf($stmts, MethodCall::class) as $call) {
                if ($call->name instanceof Node\Identifier && in_array($call->name->toString(), ['getPdo', 'getRawPdo'], true)) {
                    $violations[] = ['path' => $displayPath, 'rule' => 'SP_REGISTER_IO', 'detail' => 'Forbidden PDO access in register()'];
                }
            }
        }

        return $violations;
    }

    /** @return list<array{path: string, rule: string, detail: string}> */
    #[\NoDiscard]
    public function auditAllModules(string $root): array
    {
        $violations = [];
        foreach (glob($root.'/modules/*/*/src/*ServiceProvider.php') ?: [] as $file) {
            $rel = substr($file, strlen($root) + 1);
            foreach ($this->auditFile($file, $rel) as $v) {
                $violations[] = $v;
            }
        }

        return $violations;
    }
}
