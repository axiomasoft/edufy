# Literal callbacks — fresh semantic research

2026-10-08. Real Perplexity search ran for exact callable spelling, namespace
imports, named arguments and forwarded define; raw response in
`A2-literal-callback-research.json`. The result had no source citations, so it is
not a primary authority. PHP manual pages were separately opened and read:
[call_user_func](https://www.php.net/manual/en/function.call-user-func.php),
[call_user_func_array](https://www.php.net/manual/en/function.call-user-func-array.php),
[callables](https://www.php.net/manual/en/language.types.callable.php),
[name rules](https://www.php.net/manual/en/language.namespaces.rules.php).

The manual distinguishes the dispatcher's callback parameter from the arguments
it forwards. Array dispatcher numeric keys pass positional arguments; string keys
name target parameters, including ordering/error constraints. Callables may be
functions, methods, closures, arrays or invokable objects; language constructs
such as eval are excluded. Lexical PHP name rules alone do not validate dynamic
function strings. These facts motivate a bounded function-string mechanism,
with other callable forms and callback argument mapping left pending.

Actual standalone pinned target fixture
`artifacts/A2/literal-callbacks/php-callable-probe.php` ran via existing
`artifacts.target_php` under owned
`storage/hybrid/source-coverage/literal-callbacks/research`; PHP8.5.8, exit0,
stderr empty. Command/output/source hash receipt is
`artifacts/A2/literal-callbacks/php-callable-probe-command.json`.
Image sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad,
project/rootfs RO, network none, no DB/product/autoload.

- strlen, both dispatchers, case-insensitive spelling and one leading separator
  returned3; two leading separators threw TypeError, callback sentinel0.
- Imported alias string and unqualified source string ignored lexical namespace
  and imports, throwing TypeError/sentinel0; explicit namespaced source returned13
  and sentinel1. Imported native dispatcher alias returned3.
- `callback:` named dispatcher parameters work for both functions; array `args:`
  and target `string` array key work. They stay explicitly pending in the first
  positional-only AST mechanism rather than being misrepresented as invalid PHP.
- Absent conditional/nested targets, empty/whitespace/NUL/function-method strings
  and eval target threw TypeError/sentinel0.
- Dynamic literal dispatcher and forwarded dispatcher really returned3.
  Forwarded define returnedtrue and created a constant: producer classification
  must remain pending, not disappear when the native target lookup resolves.

Sentinel0 only measures this fixture function body. It is no universal extension
effect claim or foreign admission witness. Source scanner collects offline and
executes no product files. Dynamic literal dispatchers require explicit pending
producer coverage despite their known native function spelling; native callable
lookup does not establish transitive callback or lifecycle effects.
