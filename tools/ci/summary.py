#!/usr/bin/env python3
"""Parse JUnit XML reports and emit counts + top 10 slowest test files to stdout/summary."""

from __future__ import annotations

import argparse
import xml.etree.ElementTree as ET
from collections import defaultdict
from pathlib import Path


def summarize(paths: list[Path], label: str) -> str:
    tests = failures = errors = skipped = 0
    by_file: dict[str, float] = defaultdict(float)
    failed_cases: list[str] = []

    for path in paths:
        if not path.is_file() or path.stat().st_size == 0:
            continue
        root = ET.parse(path).getroot()
        for case in root.iter("testcase"):
            tests += 1
            file_name = case.attrib.get("file") or case.attrib.get("classname") or "unknown"
            by_file[file_name] += float(case.attrib.get("time", "0") or 0)
            if case.find("failure") is not None:
                failures += 1
                failed_cases.append(f"{file_name}::{case.attrib.get('name', '?')}")
            elif case.find("error") is not None:
                errors += 1
                failed_cases.append(f"{file_name}::{case.attrib.get('name', '?')}")
            elif case.find("skipped") is not None:
                skipped += 1

    lines = [
        f"### {label}",
        "",
        f"- Tests: **{tests}** | Failures: **{failures}** | Errors: **{errors}** | Skipped: **{skipped}**",
    ]
    if by_file:
        lines.extend(["", "Top 10 slowest files:", "", "| File | Seconds |", "| --- | ---: |"])
        for fname, secs in sorted(by_file.items(), key=lambda kv: kv[1], reverse=True)[:10]:
            lines.append(f"| `{fname}` | {secs:.2f} |")
    if failed_cases:
        lines.extend(["", "Failed / errored cases:"])
        for fc in failed_cases[:25]:
            lines.append(f"- `{fc}`")
    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--label", default="Test summary")
    parser.add_argument("--summary", type=Path)
    parser.add_argument("reports", nargs="+", type=Path)
    args = parser.parse_args()

    files: list[Path] = []
    for p in args.reports:
        if p.is_dir():
            files.extend(sorted(p.rglob("*.xml")))
        else:
            files.append(p)
    text = summarize(files, args.label)
    print(text)
    if args.summary:
        with args.summary.open("a", encoding="utf-8") as fh:
            fh.write(text + "\n")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
