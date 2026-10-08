# A2 source function/constant resolution — research

2026-10-08. Perplexity search actually executed; raw answer retained in
`a2-source-resolution-perplexity.json`. Primary PHP fallback manual opened
independently; PHP-Parser official documentation located. These are research
inputs for the next cheap batch, not implemented resolver/owner acceptance.

PHP unqualified function/constant references may try the current namespace and
then global scope. Classes do not get that fallback. Explicit function/constant
imports and qualified references need their own lexical handling; an import
or parser-resolved spelling does not establish runtime availability.
[PHP manual](https://www.php.net/manual/en/language.namespaces.fallback.php),
[name-resolution rules](https://www.php.net/manual/en/language.namespaces.rules.php).

PHP-Parser NameResolver cannot decide conditional declaration availability;
namespace candidate annotations are not unconditional bindings. Inspect the
installed parser in Edufy and prove behavior with pinned PHP8.5.8 fixtures,
not merely master documentation.
[Official parser documentation](https://github.com/nikic/PHP-Parser/blob/master/doc/component/Name_resolution.markdown).

Next implementation must distinguish explicit imports, namespace declarations,
global/native inventory and conditional declarations/unknown includes. Require
source-backed exact alternatives or keep uncertainty pending; never accept a
function solely because its short spelling looks familiar. Dynamic strings do
not use lexical namespace imports. Class-like names must remain strict.
