#!/usr/bin/env python3
"""Aggregate per-class Pest 5.5 timings from JUnit XML reports into a shards.json table."""

from __future__ import annotations

import argparse
import hashlib
import json
import xml.etree.ElementTree as ET
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path


def collect_timings(reports: list[Path]) -> dict[str, float]:
    timings: dict[str, float] = {}
    for report in reports:
        per_file: dict[str, float] = defaultdict(float)
        for case in ET.parse(report).getroot().iter("testcase"):
            cls = (case.attrib.get("classname") or "").removeprefix("P.").replace(".", "\\")
            if cls:
                per_file[cls] += float(case.attrib.get("time", "0") or 0)
        for cls, secs in per_file.items():
            timings[cls] = max(timings.get(cls, 0.0), secs)
    return {k: round(v, 3) for k, v in sorted(timings.items())}


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("reports", nargs="+", type=Path)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()

    timings = collect_timings(args.reports)
    checksum = hashlib.md5("\n".join(sorted(timings)).encode()).hexdigest()
    doc = {
        "timings": timings,
        "checksum": checksum,
        "updated_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
    }
    args.output.parent.mkdir(parents=True, exist_ok=True)
    args.output.write_text(json.dumps(doc, indent=2) + "\n")
    print(f"{args.output}: {len(timings)} classes, {sum(timings.values()):.1f}s total")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
