#!/usr/bin/env python3
"""Report tests that both passed and failed across JUnit XML files for the same commit."""

from __future__ import annotations

import argparse
import json
import xml.etree.ElementTree as ET
from collections import defaultdict
from pathlib import Path


def analyze(root_dir: Path) -> dict[str, list[str]]:
    outcomes: dict[str, set[str]] = defaultdict(set)
    for xml_path in sorted(root_dir.rglob("*.xml")):
        try:
            tree = ET.parse(xml_path)
        except ET.ParseError:
            continue
        for case in tree.getroot().iter("testcase"):
            test_id = f"{case.attrib.get('classname', '')}::{case.attrib.get('name', '')}"
            failed = case.find("failure") is not None or case.find("error") is not None
            outcomes[test_id].add("fail" if failed else "pass")
    flaky = sorted(k for k, v in outcomes.items() if {"pass", "fail"} <= v)
    return {"flaky": flaky}


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("junit_dir", type=Path)
    parser.add_argument("--json", type=Path)
    parser.add_argument("--summary", type=Path)
    args = parser.parse_args()

    result = analyze(args.junit_dir)
    if args.json:
        args.json.write_text(json.dumps(result, indent=2) + "\n")
    lines = ["### Flaky test report", "", f"- Flaky tests detected: **{len(result['flaky'])}**"]
    lines.extend(f"- `{t}`" for t in result["flaky"][:50])
    report = "\n".join(lines) + "\n"
    print(report)
    if args.summary:
        with args.summary.open("a", encoding="utf-8") as fh:
            fh.write(report)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
