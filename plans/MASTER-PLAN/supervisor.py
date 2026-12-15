#!/usr/bin/env python3
"""Multi-repository Supervisor CLI for the Edufy Master Plan.

Commands:
  preflight                      Verify host CLI tools, 9 git repos, and 10 frozen contract SHA-256 digests.
  status                         Display active profile, progress by phase/sub-plan, and upstream lock pins.
  next [--profile P] [--json]    Resolve DAG dependencies and list ready parallelizable cards (<=1 writer/repo).
  switch-profile <profile>       Atomically switch ACTIVE_PROFILE in PROGRESS.md.
  scout-prompt <TASK_ID>         Emit a compact Stage 0 read-only delta brief for a card.
  card-info <TASK_ID>            Emit JSON metadata for supervisor-kit scripts.
  mark-done <TASK_ID> ...        Atomically update PROGRESS.md and upstreams.lock.json after Stage 3 merge.
"""

from __future__ import annotations

import argparse
import datetime as dt
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys

PLAN_DIR = Path(__file__).resolve().parent
EDUFY_ROOT = PLAN_DIR.parent.parent
LOCK_FILE = PLAN_DIR / "upstreams.lock.json"
PROGRESS_FILE = PLAN_DIR / "PROGRESS.md"
PHASES_DIR = PLAN_DIR / "phases"

PROFILES: dict[str, set[str] | None] = {
    "full": None,  # all 28 cards
    "lane-a-free-tutor": {"P0.1", "P0.2", "P0.3", "P1.1", "P1.2", "P2.1", "P2.2", "P2.3", "P2.4"},
    "lane-b-f01": {"P0.7", "P0.8"},
    "lane-c-billium": {"P0.5", "P0.6", "P3.1", "P3.2", "P3.3", "P3.4"},
    "lane-d-voice": {"P0.4", "P1.3", "P4.1", "P4.2", "P4.3"},
    "phase-05-qual": {"P5.1", "P5.2", "P5.3", "P5.4", "P5.5", "P5.6"},
}

REQUIRED_TOOLS = ("git", "python3", "php", "cargo", "agy", "codex", "bwrap", "grep")
OPTIONAL_PHASE05_TOOLS = ("docker", "pytest", "composer", "ld.lld")


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def load_lock() -> dict:
    return json.loads(LOCK_FILE.read_text(encoding="utf-8"))


def save_json_atomic(path: Path, data: dict) -> None:
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    os.replace(tmp, path)


def write_text_atomic(path: Path, content: str) -> None:
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(content, encoding="utf-8")
    os.replace(tmp, path)


def parse_progress() -> tuple[str, list[dict]]:
    text = PROGRESS_FILE.read_text(encoding="utf-8")
    m_prof = re.search(r"^\>\s*\*\*ACTIVE_PROFILE:\*\*\s*`([^`]+)`", text, re.MULTILINE)
    active_profile = m_prof.group(1).strip() if m_prof else "full"

    cards: list[dict] = []
    for line in text.splitlines():
        if not line.startswith("| `P"):
            continue
        cells = [c.strip() for c in line.strip().strip("|").split("|")]
        if len(cells) < 12:
            continue
        strip_bt = lambda s: s.strip().strip("`").strip()
        deps_raw = strip_bt(cells[7])
        deps = [] if deps_raw in ("—", "-", "") else [d.strip() for d in deps_raw.split(",") if d.strip()]
        cards.append(
            {
                "task_id": strip_bt(cells[0]),
                "phase": strip_bt(cells[1]),
                "lane": strip_bt(cells[2]),
                "sub_plan": strip_bt(cells[3]),
                "repo": strip_bt(cells[4]),
                "executor": strip_bt(cells[5]),
                "reviewer": strip_bt(cells[6]),
                "deps": deps,
                "status": strip_bt(cells[8]),
                "merged_sha": strip_bt(cells[9]),
                "verdict": strip_bt(cells[10]),
                "notes": strip_bt(cells[11]),
            }
        )
    if not cards:
        raise ValueError(f"No card rows parsed from {PROGRESS_FILE}")
    return active_profile, cards


def card_file_for(task_id: str) -> Path:
    if not re.fullmatch(r"P\d+\.\d+", task_id):
        raise ValueError(f"Invalid task ID: {task_id}")
    matches = sorted(PHASES_DIR.glob(f"*/{task_id}-*.md"))
    if len(matches) != 1:
        raise ValueError(f"Expected 1 card file for {task_id}, found {len(matches)}")
    return matches[0]


def git_head(repo_path: Path) -> str:
    return subprocess.check_output(
        ["git", "-C", str(repo_path), "rev-parse", "--verify", "HEAD^{commit}"],
        text=True,
        stderr=subprocess.PIPE,
    ).strip()


def git_branch(repo_path: Path) -> str:
    return subprocess.check_output(
        ["git", "-C", str(repo_path), "rev-parse", "--abbrev-ref", "HEAD"],
        text=True,
        stderr=subprocess.PIPE,
    ).strip()


def git_toplevel(repo_path: Path) -> Path:
    out = subprocess.check_output(
        ["git", "-C", str(repo_path), "rev-parse", "--show-toplevel"],
        text=True,
        stderr=subprocess.PIPE,
    ).strip()
    return Path(out).resolve()


def repo_slug(repo_key: str) -> str:
    return re.sub(r"[^a-zA-Z0-9_-]+", "-", repo_key).strip("-").lower()


def cmd_preflight(_args: argparse.Namespace) -> int:
    lock = load_lock()
    tools = {name: shutil.which(name) for name in REQUIRED_TOOLS}
    optional_tools = {name: shutil.which(name) for name in OPTIONAL_PHASE05_TOOLS}

    repos_report: dict[str, dict] = {}
    repo_errors = False
    for key, info in lock["repositories"].items():
        rpath = Path(info["path"]).resolve()
        try:
            top = git_toplevel(rpath)
            if top != rpath:
                raise ValueError(f"{rpath} is not a standalone git toplevel (got {top})")
            live_head = git_head(rpath)
            live_branch = git_branch(rpath)
            expected = info["promoted_commit"] or info["base_commit"]
            repos_report[key] = {
                "path": str(rpath),
                "branch": live_branch,
                "expected_branch": info["branch"],
                "live_head": live_head,
                "pinned_head": expected,
                "head_matches_pin": live_head == expected,
            }
        except (OSError, ValueError, subprocess.CalledProcessError) as exc:
            repo_errors = True
            repos_report[key] = {"path": str(rpath), "error": str(exc)}

    contracts_report: dict[str, dict] = {}
    contract_errors = False
    for rel, expected_digest in lock["frozen_contracts"].items():
        fpath = PLAN_DIR / rel
        if not fpath.is_file():
            contract_errors = True
            contracts_report[rel] = {"error": "missing file", "expected": expected_digest}
            continue
        actual_digest = f"sha256:{sha256_file(fpath)}"
        ok = actual_digest == expected_digest
        if not ok:
            contract_errors = True
        contracts_report[rel] = {"ok": ok, "digest": actual_digest}

    active_profile, cards = parse_progress()
    cards_ok = True
    missing_cards: list[str] = []
    for c in cards:
        try:
            card_file_for(c["task_id"])
        except ValueError:
            cards_ok = False
            missing_cards.append(c["task_id"])

    payload = {
        "active_profile": active_profile,
        "cards_total": len(cards),
        "cards_ok": cards_ok,
        "missing_cards": missing_cards,
        "required_tools": tools,
        "optional_phase05_tools": optional_tools,
        "repositories": repos_report,
        "frozen_contracts_ok": not contract_errors,
        "frozen_contracts_count": len(contracts_report),
    }
    if contract_errors:
        payload["frozen_contracts_errors"] = {
            k: v for k, v in contracts_report.items() if not v.get("ok")
        }

    print(json.dumps(payload, ensure_ascii=False, indent=2))
    missing_req = any(v is None for v in tools.values())
    return int(missing_req or repo_errors or contract_errors or not cards_ok)


def cmd_status(_args: argparse.Namespace) -> int:
    active_profile, cards = parse_progress()
    lock = load_lock()
    by_status = {"DONE": 0, "IN_PROGRESS": 0, "PENDING": 0, "OTHER": 0}
    by_phase: dict[str, dict[str, int]] = {}
    by_plan: dict[str, dict[str, int]] = {}

    for c in cards:
        st = c["status"] if c["status"] in by_status else "OTHER"
        by_status[st] += 1
        ph = f"Phase {c['phase']}"
        by_phase.setdefault(ph, {"DONE": 0, "TOTAL": 0})
        by_phase[ph]["TOTAL"] += 1
        if c["status"] == "DONE":
            by_phase[ph]["DONE"] += 1
        sp = c["sub_plan"]
        by_plan.setdefault(sp, {"DONE": 0, "TOTAL": 0})
        by_plan[sp]["TOTAL"] += 1
        if c["status"] == "DONE":
            by_plan[sp]["DONE"] += 1

    print(f"Edufy Master Plan · ACTIVE_PROFILE={active_profile}")
    print(
        f"Overall: {by_status['DONE']}/{len(cards)} DONE "
        f"(IN_PROGRESS={by_status['IN_PROGRESS']}, PENDING={by_status['PENDING']})"
    )
    print("\nBy Phase:")
    for ph in sorted(by_phase):
        row = by_phase[ph]
        print(f"  {ph:10s}: {row['DONE']:2d}/{row['TOTAL']:2d}")
    print("\nBy Sub-Plan:")
    for sp in sorted(by_plan):
        row = by_plan[sp]
        print(f"  {sp:20s}: {row['DONE']:2d}/{row['TOTAL']:2d}")
    print("\nUpstream Locks:")
    for key, info in lock["repositories"].items():
        pin = (info["promoted_commit"] or info["base_commit"])[:10]
        tag = "promoted" if info["promoted_commit"] else "base"
        print(f"  {key:24s}: {pin} ({tag}, branch={info['branch']})")
    return 0


def cmd_next(args: argparse.Namespace) -> int:
    active_profile, cards = parse_progress()
    profile = args.profile or active_profile
    if profile not in PROFILES:
        raise ValueError(f"Unknown profile '{profile}'. Valid: {', '.join(sorted(PROFILES))}")

    allowed = PROFILES[profile]
    status_by_id = {c["task_id"]: c["status"] for c in cards}
    busy_repos = {c["repo"] for c in cards if c["status"] == "IN_PROGRESS"}

    ready: list[dict] = []
    blocked_external: list[dict] = []
    for c in cards:
        if allowed is not None and c["task_id"] not in allowed:
            continue
        if c["status"] != "PENDING":
            continue
        unmet = [d for d in c["deps"] if status_by_id.get(d) != "DONE"]
        if not unmet:
            ready.append(c)
        elif allowed is not None:
            ext_unmet = [d for d in unmet if d not in allowed]
            if ext_unmet and len(ext_unmet) == len(unmet):
                blocked_external.append({"task_id": c["task_id"], "external_deps": ext_unmet})

    # Select at most 1 recommended card per free repo for concurrent dispatch
    dispatch_batch: list[dict] = []
    claimed_repos = set(busy_repos)
    for c in ready:
        if c["repo"] in claimed_repos:
            continue
        claimed_repos.add(c["repo"])
        dispatch_batch.append(c)

    if args.json:
        print(
            json.dumps(
                {
                    "profile": profile,
                    "busy_repos": sorted(busy_repos),
                    "ready_all": [c["task_id"] for c in ready],
                    "recommended_parallel_batch": [
                        {
                            "task_id": c["task_id"],
                            "repo": c["repo"],
                            "lane": c["lane"],
                            "executor": c["executor"],
                            "reviewer": c["reviewer"],
                            "cmd": f"plans/MASTER-PLAN/supervisor-kit/run-card.sh --card {c['task_id']}",
                        }
                        for c in dispatch_batch
                    ],
                    "blocked_by_other_lane": blocked_external,
                },
                ensure_ascii=False,
                indent=2,
            )
        )
        return 0

    print(f"Profile: {profile} · Ready cards: {len(ready)} · Parallel batch (<=1 writer/repo): {len(dispatch_batch)}")
    if not dispatch_batch:
        print("No dispatchable cards right now.")
    else:
        for c in dispatch_batch:
            print(
                f"  - {c['task_id']:4s} [{c['lane']:6s}] repo={c['repo']:22s} "
                f"exec={c['executor']:14s} rev={c['reviewer']}"
            )
            print(f"    plans/MASTER-PLAN/supervisor-kit/run-card.sh --card {c['task_id']}")
    if blocked_external:
        print("\nWaiting on prerequisite card(s) outside current profile:")
        for item in blocked_external:
            print(f"  - {item['task_id']}: requires {', '.join(item['external_deps'])}")
    return 0


def cmd_switch_profile(args: argparse.Namespace) -> int:
    profile = args.profile
    if profile not in PROFILES:
        raise ValueError(f"Unknown profile '{profile}'. Valid: {', '.join(sorted(PROFILES))}")
    text = PROGRESS_FILE.read_text(encoding="utf-8")
    new_text, count = re.subn(
        r"^(\>\s*\*\*ACTIVE_PROFILE:\*\*\s*)`[^`]+`",
        rf"\1`{profile}`",
        text,
        count=1,
        flags=re.MULTILINE,
    )
    if count != 1:
        raise ValueError(f"Could not find ACTIVE_PROFILE header in {PROGRESS_FILE}")
    write_text_atomic(PROGRESS_FILE, new_text)
    print(f"ACTIVE_PROFILE switched to '{profile}' in {PROGRESS_FILE}")
    return 0


def cmd_card_info(args: argparse.Namespace) -> int:
    _, cards = parse_progress()
    lock = load_lock()
    card = next((c for c in cards if c["task_id"] == args.task), None)
    if not card:
        raise ValueError(f"Unknown task ID: {args.task}")
    repo_info = lock["repositories"][card["repo"]]
    cpath = card_file_for(card["task_id"])
    out = {
        **card,
        "card_path": str(cpath),
        "card_rel_path": str(cpath.relative_to(EDUFY_ROOT)),
        "repo_key": card["repo"],
        "repo_path": repo_info["path"],
        "repo_slug": repo_slug(card["repo"]),
        "branch": repo_info["branch"],
        "base_commit": repo_info["base_commit"],
        "promoted_commit": repo_info["promoted_commit"],
    }
    print(json.dumps(out, ensure_ascii=False, indent=2))
    return 0


def cmd_scout_prompt(args: argparse.Namespace) -> int:
    _, cards = parse_progress()
    lock = load_lock()
    card = next((c for c in cards if c["task_id"] == args.task), None)
    if not card:
        raise ValueError(f"Unknown task ID: {args.task}")
    cpath = card_file_for(card["task_id"])
    raw = cpath.read_bytes()
    source = raw.decode("utf-8")
    m_start = re.search(r"^## 1\.", source, re.MULTILINE)
    m_end = re.search(r"^## 3\.", source, re.MULTILINE)
    if not m_start or not m_end:
        raise ValueError(f"Missing §1–§2 in {cpath.name}")

    repo_info = lock["repositories"][card["repo"]]
    rpath = Path(repo_info["path"]).resolve()
    live_sha = git_head(rpath)
    pinned_sha = repo_info["promoted_commit"] or repo_info["base_commit"]

    print(f"Stage 0 / {card['task_id']} / read-only Context Scout (agy/gemini-4-hydrogen-low)")
    print(f"Plan card: {cpath.relative_to(EDUFY_ROOT)}")
    print(f"card_sha256: {hashlib.sha256(raw).hexdigest()}")
    print(f"Target repository: {rpath} (branch={repo_info['branch']})")
    print(f"Pinned SHA: {pinned_sha}")
    print(f"Live HEAD : {live_sha}")
    print(
        "INSTRUCTIONS: Read ONLY §1–§2 below and verify live file paths, symbol signatures, "
        "line numbers, migration numbers, and test runner commands in the target repository at HEAD. "
        "Do NOT dump full specs or edit any file. Return a crisp Markdown delta brief (<= 3000 tokens) "
        "listing exact path:line anchors and any actionable blockers."
    )
    print("\n" + source[m_start.start():m_end.start()].strip())
    return 0


def cmd_mark_done(args: argparse.Namespace) -> int:
    _, cards = parse_progress()
    target = next((c for c in cards if c["task_id"] == args.task), None)
    if not target:
        raise ValueError(f"Unknown task ID: {args.task}")

    text = PROGRESS_FILE.read_text(encoding="utf-8")
    lines = text.splitlines()
    updated = False
    new_lines: list[str] = []
    done_count = 0

    for line in lines:
        if line.startswith(f"| `{args.task}` |"):
            cells = [c.strip() for c in line.strip().strip("|").split("|")]
            if args.exec_used:
                cells[5] = f"`{args.exec_used}`"
            if args.rev_used:
                cells[6] = f"`{args.rev_used}`"
            cells[8] = "`DONE`"
            cells[9] = f"`{args.sha[:12]}`"
            cells[10] = f"`{args.verdict}`"
            if args.notes:
                cells[11] = args.notes
            line = "| " + " | ".join(cells) + " |"
            updated = True
        if line.startswith("| `P") and "| `DONE` |" in line:
            done_count += 1
        new_lines.append(line)

    if not updated:
        raise ValueError(f"Could not locate table row for {args.task} in {PROGRESS_FILE}")

    joined = "\n".join(new_lines) + "\n"
    joined = re.sub(
        r"(\*\*Статус программы:\*\*\s*`)\d+\s*/\s*\d+\s*DONE(`)",
        rf"\g<1>{done_count} / {len(cards)} DONE\g<2>",
        joined,
        count=1,
    )
    joined = joined.replace("- *(ожидает старта исполнения)*\n", "")
    ts = dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%d %H:%M UTC")
    entry = (
        f"- [{ts}] `{args.task}` ({target['repo']}) · sha=`{args.sha[:12]}` · "
        f"verdict=`{args.verdict}` · exec=`{args.exec_used or target['executor']}` · "
        f"rev=`{args.rev_used or target['reviewer']}`"
    )
    if args.notes:
        entry += f" · {args.notes}"
    if f"`{args.task}`" not in joined.split("## Хронология слияний")[-1]:
        joined = joined.rstrip("\n") + "\n" + entry + "\n"
    write_text_atomic(PROGRESS_FILE, joined)

    # Update upstreams.lock.json promoted_commit unless --no-lock-update
    if not args.no_lock_update and args.sha not in ("—", "verification-only"):
        lock = load_lock()
        full_sha = args.sha
        if len(full_sha) < 40:
            rpath = Path(lock["repositories"][target["repo"]]["path"])
            full_sha = git_head(rpath)
        lock["repositories"][target["repo"]]["promoted_commit"] = full_sha
        save_json_atomic(LOCK_FILE, lock)

    print(f"Marked {args.task} DONE ({done_count}/{len(cards)}) · repo={target['repo']} · sha={args.sha[:12]}")
    return 0


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(description=__doc__)
    sub = p.add_subparsers(dest="command", required=True)

    sub.add_parser("preflight", help="verify tools, 9 git repos, and 10 frozen contract digests")
    sub.add_parser("status", help="print active profile and progress summary")

    p_next = sub.add_parser("next", help="list ready cards respecting DAG and <=1 writer/repo")
    p_next.add_argument("--profile", choices=sorted(PROFILES), default=None)
    p_next.add_argument("--json", action="store_true")

    p_sw = sub.add_parser("switch-profile", help="switch ACTIVE_PROFILE in PROGRESS.md")
    p_sw.add_argument("profile", choices=sorted(PROFILES))

    p_ci = sub.add_parser("card-info", help="emit JSON metadata for a task card")
    p_ci.add_argument("task")

    p_sc = sub.add_parser("scout-prompt", help="emit Stage 0 read-only delta brief for a card")
    p_sc.add_argument("task")

    p_md = sub.add_parser("mark-done", help="atomically mark card DONE in PROGRESS.md and upstreams.lock.json")
    p_md.add_argument("task")
    p_md.add_argument("--sha", required=True)
    p_md.add_argument("--verdict", default="APPROVED")
    p_md.add_argument("--exec", dest="exec_used", default=None)
    p_md.add_argument("--rev", dest="rev_used", default=None)
    p_md.add_argument("--notes", default="")
    p_md.add_argument("--no-lock-update", action="store_true")
    return p


def main() -> int:
    parser = build_parser()
    args = parser.parse_args()
    dispatch = {
        "preflight": cmd_preflight,
        "status": cmd_status,
        "next": cmd_next,
        "switch-profile": cmd_switch_profile,
        "card-info": cmd_card_info,
        "scout-prompt": cmd_scout_prompt,
        "mark-done": cmd_mark_done,
    }
    return dispatch[args.command](args)


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        sys.exit(1)
