#!/usr/bin/env python3
"""Read one digest-bound historical E8 clause without loading it into model context."""
import argparse
import hashlib
import json
from pathlib import Path


def canonical_sha(value):
    raw = json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
    return hashlib.sha256(raw.encode()).hexdigest()


def read_row(plan, *, inv=None, source=None, ac=None):
    index_raw = (plan / "artifacts/D6-inputs/source-index.json").read_bytes()
    scope = json.loads((plan / "artifacts/D6-inputs/source-scope.json").read_text())
    if hashlib.sha256(index_raw).hexdigest() != scope["index_sha256"]:
        raise ValueError("source index digest mismatch")
    index = json.loads(index_raw)
    if index.get("schema") != "edufy-e8-source-index/v1":
        raise ValueError("unsupported source index")
    raw = (plan / "artifacts/P5.5-attempt2-source-inventory.json").read_bytes()
    if hashlib.sha256(raw).hexdigest() != index["source_sha256"]:
        raise ValueError("historical source digest mismatch")
    inventory = json.loads(raw)
    if inv is not None:
        rows = [row for row in inventory["invariants"] if row["invariant"] == inv]
        indexed = [row for row in index["invariants"] if row[0] == inv]
    else:
        rows = [row for row in inventory["fsm_acceptance"]
                if row["source"] == source and row["ac"] == ac]
        indexed = [row for row in index["fsm_acceptance"]
                   if index["sources"][row[1]] == source and row[0] == ac]
    if len(rows) != 1 or len(indexed) != 1:
        raise ValueError("select exactly one known INV or source+AC")
    if canonical_sha(rows[0]) != indexed[0][-1]:
        raise ValueError("original clause row digest mismatch")
    return rows[0]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--inv", type=int)
    parser.add_argument("--source")
    parser.add_argument("--ac")
    args = parser.parse_args()
    if not ((args.inv is not None and args.source is None and args.ac is None)
            or (args.inv is None and args.source is not None and args.ac is not None)):
        parser.error("use --inv N or --source <exact source path> --ac AC-N")
    try:
        value = read_row(Path(__file__).resolve().parents[2],
                         inv=args.inv, source=args.source, ac=args.ac)
    except (OSError, ValueError, KeyError) as exc:
        parser.exit(1, f"source row unavailable: {exc}\n")
    print(json.dumps(value, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
