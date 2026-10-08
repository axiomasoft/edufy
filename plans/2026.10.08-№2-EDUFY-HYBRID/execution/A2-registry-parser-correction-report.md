# A2 registry parser correction report

2026-10-09. Bounded nonproduction prototype correction after the independent R2
finding. This report makes no acceptance or implementation-completion claim; the
changed parser bytes are ready for independent reviewer recheck.

The witness parser now checks PHP token IDs before provider/class/witness
extraction and throws `unsupported-alternative-syntax` when it sees any of
`T_ENDIF`, `T_ENDFOR`, `T_ENDFOREACH`, `T_ENDWHILE`, `T_ENDSWITCH`, or
`T_ENDDECLARE`. The guard rejects a whole source file conservatively. It does not
inspect strings or comments, and keeps the existing paired-brace conditional
positive fixtures and actual Files/Contingent provider witnesses intact. The
bounded grammar amendment is in
[A2-registry-provenance-detail.md](A2-registry-provenance-detail.md).

Before editing, the exact original parser bytes and author's original host and
target receipts were copied to
[the owned baseline directory](../artifacts/A2/registry-parser-correction/baseline/).
The baseline manifest records the parser SHA-256
`261e42f929c2ff87ef91385dcf7538b1008c77d23565a8a2b31c5fe356ff2bd6` and both
receipt hashes. Author-owned files and receipts were not overwritten.

The corrected owned parser copy passed the existing 77-case author proof and all
34 retained independent fixture cases on host PHP 8.4.1 and target PHP 8.5.8.
All 16 prior false witnesses now reject with the exact required reason. The other
18 independent cases meet their expected result, including direct statements,
braced-control positives, strings/comments, actual Files/Contingent source, and
reflection binding. Author proof reports all 77 checks PASS. Both harnesses exit
0 with empty stderr. The author proof records zero application boot, owner
construction, owner methods, DB, and product autoload effects; the independent
proof records zero foreign-autoload calls.

Actual provider bytes were only tokenized: Files SHA-256
`23d1819cbb60f9a5d9d26704116a1ba750e1aa5d13770c1c169347278d843f1b`, Contingent
SHA-256 `02f7f454a086f19769679e7ebb7129b65e89e40b08d0f94a4bb2aee501e9062f`.
No product PHP, database, or application boot was used. The target runner used the
existing pinned PHP 8.5.8 helper, readonly container, network mode `none`, no
ports, owned writable output directories, and recorded cleanup receipts.

Reproduction uses the copied harness and distinct owned output paths:

- `python3 artifacts/A2/registry-parser-correction/run-correction.py host`
- `python3 artifacts/A2/registry-parser-correction/run-correction.py target`

The corrected parser SHA-256 is
`2221c7b9f0d6213d23edead010e71ebf70d09c514210e1a3e93ad278b889735a`. Exact argv,
source hashes, PHP versions, full proof output, rejection reasons, effects and
target isolation/cleanup are retained in the correction artifact's host and
target receipts. Generated fixtures and output are under
`storage/hybrid/registry-parser-correction/`.

This correction addresses only the nonproduction witness grammar. The reviewer
must independently recheck the corrected parser and receipts before any
acceptance or production implementation decision.
