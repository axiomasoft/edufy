#!/usr/bin/env python3
"""Read-only audit-package validation. Does not run product/DB tests."""
import json
import re
import sys
from pathlib import Path

PACK = Path(__file__).resolve().parent
ROOT = PACK.parents[1]
MODELS = {"Composer 2.5": "default", "Grok 4.6": "high"}
STATUSES = {"NOT_STARTED", "IN_PROGRESS", "VERIFIED", "BLOCKED", "REOPENED"}
EXPECTED = {f"F{i:02}" for i in range(1, 20)} | {f"S{i:02}" for i in range(1, 11)} | {f"Q{i:02}" for i in range(1, 4)} | {"NAMING"}


def validate_manifest(data):
    errors = []
    stages = data.get("stages", [])
    ids = [s["id"] for s in stages]
    by_id = {s["id"]: s for s in stages}
    if len(ids) != len(set(ids)):
        errors.append("duplicate stage IDs")
    findings = set()
    exact_findings = []
    for s in stages:
        sid = s["id"]
        if s.get("execution_model") not in MODELS:
            errors.append(f"{sid}: invalid execution model")
        elif s.get("execution_effort") != MODELS[s["execution_model"]]:
            errors.append(f"{sid}: invalid execution effort")
        if not s.get("model_rationale"):
            errors.append(f"{sid}: missing routing rationale")
        if s.get("review_required"):
            if s.get("review_model") not in MODELS or s.get("review_model") == s.get("execution_model"):
                errors.append(f"{sid}: reviewer must be another supported model")
            elif s.get("review_effort") != MODELS[s["review_model"]]:
                errors.append(f"{sid}: invalid review effort")
        elif s.get("review_model") is not None or s.get("review_effort") is not None:
            errors.append(f"{sid}: ambiguous optional review configuration")
        for dep in s["depends_on"]:
            if dep not in by_id:
                errors.append(f"{sid}: unknown dependency {dep}")
        exact_findings.extend(s["findings"])
        findings.update(x.split(":")[0] for x in s["findings"])
    if len(exact_findings) != len(set(exact_findings)):
        errors.append("duplicate exact finding ownership")
    if findings != EXPECTED:
        errors.append(f"finding coverage mismatch: missing={sorted(EXPECTED-findings)}, extra={sorted(findings-EXPECTED)}")
    visiting, visited = set(), set()

    def walk(sid):
        if sid in visiting:
            errors.append(f"cycle at {sid}")
            return
        if sid in visited or sid not in by_id:
            return
        visiting.add(sid)
        for dep in by_id[sid]["depends_on"]:
            walk(dep)
        visiting.remove(sid)
        visited.add(sid)

    walk("E17")
    if visited != set(ids):
        errors.append("E17 dependency closure does not cover all stages")
    for sid in ids:
        walk(sid)
    if by_id.get("E17", {}).get("execution_model") != "Grok 4.6":
        errors.append("E17 must use Grok 4.6")
    if by_id.get("E17", {}).get("review_model") != "Composer 2.5":
        errors.append("E17 requires Composer cross-review")
    return errors


def validate_package():
    data = json.loads((PACK / "stages.json").read_text())
    errors = validate_manifest(data)
    rows = {}
    for line in (PACK / "progress.md").read_text().splitlines():
        if not line.startswith("| [E"):
            continue
        cells = [c.strip() for c in line.strip("|").split("|")]
        match = re.fullmatch(r"\[(E\d+[a-z]*)\]\(([^)]+)\)", cells[0])
        if not match or len(cells) != 7:
            errors.append("invalid progress row: " + line)
            continue
        sid = match.group(1)
        if sid in rows:
            errors.append("duplicate progress row: " + sid)
        rows[sid] = (match.group(2), cells)
    stages = {s["id"]: s for s in data["stages"]}
    if set(rows) != set(stages):
        errors.append("progress/manifest stage sets differ")
    source_count = 0
    for sid, s in stages.items():
        card = PACK / s["card"]
        if not card.is_file():
            errors.append(f"{sid}: missing card")
            continue
        text = card.read_text()
        expected_deps = ", ".join(s["depends_on"]) or "нет"
        if f"Зависимости: {expected_deps}." not in text:
            errors.append(f"{sid}: card dependencies drift")
        if f"Исполнитель: **{s['execution_model']}**; effort: **{s['execution_effort']}**." not in text:
            errors.append(f"{sid}: card routing drift")
        if s["review_required"] and f"reviewer: **{s['review_model']}** ({s['review_effort']})" not in text:
            errors.append(f"{sid}: card reviewer drift")
        for finding in s["findings"]:
            if finding not in text:
                errors.append(f"{sid}: card finding missing {finding}")
        for rel in s["read"] + s["tests"]:
            source_count += 1
            if not (ROOT / rel).exists():
                errors.append(f"{sid}: missing source {rel}")
        if sid not in rows:
            continue
        card_link, cells = rows[sid]
        model_label = s["execution_model"] + (" · high" if s["execution_effort"] == "high" else "")
        review_label = (s["review_model"] + (" · high" if s["review_effort"] == "high" else "")) if s["review_required"] else "—"
        if (card_link, cells[1], cells[2], cells[3], cells[4]) != (s["card"], s["title"], ", ".join(s["depends_on"]) or "—", model_label, review_label):
            errors.append(f"{sid}: progress projection drift")
        if cells[5] not in STATUSES:
            errors.append(f"{sid}: invalid status {cells[5]}")
        if cells[5] == "VERIFIED":
            if not (PACK / "evidence" / f"{sid}.md").is_file():
                errors.append(f"{sid}: VERIFIED without stage evidence")
            if cells[6] == "—" or "](" not in cells[6]:
                errors.append(f"{sid}: VERIFIED without linked evidence")
            if s["review_required"] and not (PACK / "evidence" / f"{sid}-review.md").is_file():
                errors.append(f"{sid}: VERIFIED without required review report")
            for dep in s["depends_on"]:
                if dep in rows and rows[dep][1][5] != "VERIFIED":
                    errors.append(f"{sid}: VERIFIED with unverified dependency {dep}")
    links = 0
    for f in PACK.rglob("*.md"):
        for target in re.findall(r"\]\(([^)]+)\)", f.read_text()):
            if "://" in target or target.startswith("#"):
                continue
            links += 1
            if not (f.parent / target.split("#")[0]).exists():
                errors.append(f"broken link in {f.relative_to(PACK)}: {target}")
    return {
        "stage_count": len(stages),
        "primary_models": {m: sum(s["execution_model"] == m for s in stages.values()) for m in MODELS},
        "required_reviews": sum(s["review_required"] for s in stages.values()),
        "source_paths_checked": source_count,
        "local_links_checked": links,
        "errors": errors,
        "scope": "Package consistency only; no product tests or model execution.",
    }


if __name__ == "__main__":
    result = validate_package()
    print(json.dumps(result, ensure_ascii=False, indent=2))
    sys.exit(bool(result["errors"]))

