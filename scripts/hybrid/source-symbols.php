<?php
declare(strict_types=1);

// Internal offline AST helper. No source file or product autoload is executed.
final class SourceSymbols extends PhpParser\NodeVisitorAbstract
{
    public array $functions = [];
    public array $constants = [];
    public array $runtimeProducers = [];
    public array $hasGoto = [];
    public array $lookups = [];
    public array $callbacks = [];
    private array $stack = [];

    public function __construct(private string $path, private string $sha256) {}

    public static function key(string $name, string $kind): string
    {
        $name = ltrim($name, '\\');
        if ($kind === 'functions') { return strtolower($name); }
        $split = strrpos($name, '\\');
        return $split === false ? $name : strtolower(substr($name, 0, $split)).substr($name, $split);
    }

    public static function functionLiteral(string $spelling): ?string
    {
        if (preg_match('//u', $spelling) !== 1) { return null; }
        $name = str_starts_with($spelling, '\\') ? substr($spelling, 1) : $spelling;
        foreach (explode('\\', $name) as $part) {
            if (preg_match('/\A[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\z/', $part) !== 1) {
                return null;
            }
        }
        return $name;
    }

    public static function callbackDispatcher(PhpParser\Node\Expr\FuncCall $node): ?string
    {
        if ($node->name instanceof PhpParser\Node\Name) {
            $name = (string) ($node->name->getAttribute('resolvedName') ?? $node->name);
        } elseif ($node->name instanceof PhpParser\Node\Scalar\String_) {
            $name = self::functionLiteral($node->name->value) ?? '';
        } else {
            return null;
        }
        $name = strtolower($name);
        return in_array($name, ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'], true)
            ? $name : null;
    }

    private function direct(): bool
    {
        return !$this->stack || count($this->stack) === 1 && $this->stack[0] instanceof PhpParser\Node\Stmt\Namespace_;
    }

    private function declaration(PhpParser\Node $node, string $name, string $availability): array
    {
        return ['name' => $name, 'path' => $this->path, 'sha256' => $this->sha256,
            'byte_span' => [$node->getStartFilePos(), $node->getEndFilePos() + 1], 'availability' => $availability];
    }

    public function enterNode(PhpParser\Node $node)
    {
        if ($node instanceof PhpParser\Node\Stmt\Function_) {
            $name = (string) $node->namespacedName;
            $this->functions[self::key($name, 'functions')][] = $this->declaration($node, $name,
                $this->direct() ? 'file_compile_function' : 'runtime_function');
        } elseif ($node instanceof PhpParser\Node\Stmt\Const_) {
            foreach ($node->consts as $constant) {
                $name = (string) $constant->namespacedName;
                $entry = $this->declaration($node, $name, 'runtime_const');
                // PHP only permits namespace const in a direct statement list.
                $this->constants[self::key($name, 'constants')][] = $entry;
            }
        } elseif ($node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Name
            && (strtolower($node->name->getLast()) === 'define'
                || strtolower((string) $node->name->getAttribute('resolvedName')) === 'define')) {
            // A possibly shadowed define is only a potential declaration, never availability.
            $value = $node->args[0]->value ?? null;
            if ($value instanceof PhpParser\Node\Scalar\String_ && preg_match('//u', $value->value) === 1) {
                $name = ltrim($value->value, '\\');
                $this->constants[self::key($name, 'constants')][] = $this->declaration($node, $name, 'runtime_define');
            } else {
                $this->producer($node, 'dynamic_define');
            }
        } elseif ($node instanceof PhpParser\Node\Expr\Eval_) {
            $this->producer($node, 'eval');
        } elseif ($node instanceof PhpParser\Node\Expr\Include_) {
            $this->producer($node, 'include_load');
        }
        if ($node instanceof PhpParser\Node\Expr\FuncCall && self::callbackDispatcher($node) !== null) {
            $this->producer($node, 'runtime_callback');
        }
        if ($node instanceof PhpParser\Node\Stmt\Goto_) { $this->hasGoto[$this->path] = true; }
        $this->stack[] = $node;
        return null;
    }

    private function producer(PhpParser\Node $node, string $mechanism): void
    {
        $this->runtimeProducers[] = ['path' => $this->path, 'sha256' => $this->sha256,
            'byte_span' => [$node->getStartFilePos(), $node->getEndFilePos() + 1], 'mechanism' => $mechanism];
    }

    public function leaveNode(PhpParser\Node $node)
    {
        array_pop($this->stack);
        return null;
    }

    public function lookup(array $candidates, string $kind, string $path, array $span, string $enclosing, array $native): array
    {
        $inventory = $this->{$kind};
        $lookup = ['symbol_kind' => $kind, 'candidates' => $candidates, 'selected' => null, 'status' => 'missing'];
        foreach ($candidates as $index => $candidate) {
            $key = self::key($candidate, $kind);
            $entries = $inventory[$key] ?? [];
            if (isset($native[$kind][$key])) {
                $lookup['selected'] = $native[$kind][$key];
                $lookup['status'] = 'native';
                return $lookup;
            }
            if ($entries) {
                $entry = count($entries) === 1 ? $entries[0] : null;
                if ($entry !== null && $entry['path'] === $path) {
                    if ($entry['availability'] === 'file_compile_function') {
                        $lookup['selected'] = $entry['name'];
                        $lookup['status'] = 'same_file_function';
                        return $lookup;
                    }
                    if ($entry['availability'] === 'runtime_const' && $entry['byte_span'][1] <= $span[0]
                        && $enclosing === '<file>' && !isset($this->hasGoto[$path])) {
                        $lookup['selected'] = $entry['name'];
                        $lookup['status'] = 'same_file_prior_const';
                        return $lookup;
                    }
                }
                $lookup['status'] = count($candidates) > 1 && $index === 0
                    ? 'namespace_availability_pending' : 'exact_name_availability_pending';
                return $lookup;
            }
        }
        return $lookup;
    }
}
