#!/usr/bin/env python3
"""Helper for run.sh: reads the plan state and decides what to run next.

Only the Python 3 standard library is used. The helper never writes to the
repository; it reads status.json, grok/results/<ID>.json and grok/iteration.md.

Per-iteration status is resolved in this order (first hit wins):
  1. status.json -> "iterations"[<ID>]  (string, or object with "status"/"review")
     also accepted: a list of {"id": ..., "status": ...}
  2. grok/results/<ID>.json -> "status" (and optional "review")
  3. status.json -> "slices"[<slice>] == "done"  (e.g. A1)
  4. otherwise "todo"

Subcommands (all print JSON unless stated otherwise):
  next    [--only ID] [--force] [--ignore-decisions]
  status  ID                      -> {"id","status","review"}
  verify  ID --before-json JSON   -> {"ok": bool, "reasons": [...]}
  prompt  ID --mode new|resume|fix [--retry-reason TEXT]   (plain text)
  table                            (plain text)
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path

DONE = {"done", "accepted", "complete", "completed"}
# Non-gate iterations in ready_for_review count as finished for progression:
# Codex reviews them together at the next gate (README §6).
FINISHED_NON_GATE = DONE | {"ready_for_review"}
BLOCKED = {"blocked"}
NEEDS_CHANGES = {"needs_changes", "changes_requested"}
EMPTY_DECISION = {"", "-", "—", "–", "нет", "none", "n/a", "na", "null", "[]", "не требуется", "no"}
DEFAULT_GATES = ["A2.3", "A2.5", "A5.2", "B5.1", "C6.2", "D4.1"]
DOC_BY_LETTER = {"P": "grok/01-A.md", "A": "grok/01-A.md", "B": "grok/02-B.md",
                 "C": "grok/03-C.md", "D": "grok/04-D.md"}


def norm(value) -> str:
    return str(value or "").strip().lower().replace("-", "_").replace(" ", "_")


class Plan:
    def __init__(self, plan_dir: Path):
        self.dir = plan_dir
        self.status_path = plan_dir / "status.json"
        try:
            self.status = json.loads(self.status_path.read_text(encoding="utf-8"))
        except FileNotFoundError:
            die(f"status.json not found: {self.status_path}")
        except json.JSONDecodeError as exc:
            die(f"status.json is not valid JSON: {exc}")
        self.order = list(self.status.get("iteration_order") or [])
        if not self.order:
            die("status.json has no iteration_order")
        self.gates = list(self.status.get("review_gates") or DEFAULT_GATES)

    # ---- status resolution -------------------------------------------------
    def _from_status_map(self, it_id: str):
        its = self.status.get("iterations")
        entry = None
        if isinstance(its, dict):
            entry = its.get(it_id)
        elif isinstance(its, list):
            for item in its:
                if isinstance(item, dict) and item.get("id") == it_id:
                    entry = item
                    break
        if entry is None:
            return None
        if isinstance(entry, str):
            return {"status": norm(entry), "review": "", "source": "status.json:iterations"}
        if isinstance(entry, dict):
            return {"status": norm(entry.get("status")),
                    "review": norm(entry.get("review") or entry.get("review_status")),
                    "source": "status.json:iterations"}
        return None

    def results_path(self, it_id: str) -> Path:
        return self.dir / "grok" / "results" / f"{it_id}.json"

    def _from_results(self, it_id: str):
        path = self.results_path(it_id)
        if not path.is_file():
            return None
        try:
            data = json.loads(path.read_text(encoding="utf-8"))
        except (json.JSONDecodeError, UnicodeDecodeError):
            return {"status": "invalid_results_json", "review": "", "source": str(path)}
        if not isinstance(data, dict):
            return None
        return {"status": norm(data.get("status")),
                "review": norm(data.get("review") or data.get("review_status")),
                "source": "results"}

    def _from_slices(self, it_id: str):
        slices = self.status.get("slices") or {}
        key = it_id.split(".")[0]
        if norm(slices.get(key)) in DONE:
            return {"status": "done", "review": "", "source": "status.json:slices"}
        return None

    def state(self, it_id: str) -> dict:
        for getter in (self._from_status_map, self._from_results, self._from_slices):
            st = getter(it_id)
            if st and st.get("status"):
                st.setdefault("review", "")
                st["id"] = it_id
                return st
        return {"id": it_id, "status": "todo", "review": "", "source": "default"}

    def is_gate(self, it_id: str) -> bool:
        return it_id in self.gates

    def gate_accepted(self, st: dict) -> bool:
        return st["status"] in DONE or st["review"] in {"accepted"}

    def needs_changes(self, st: dict) -> bool:
        return st["status"] in NEEDS_CHANGES or st["review"] in NEEDS_CHANGES

    def finished(self, st: dict) -> bool:
        if self.is_gate(st["id"]):
            return self.gate_accepted(st)
        return st["status"] in FINISHED_NON_GATE

    # ---- documents ---------------------------------------------------------
    def iteration_doc(self, it_id: str) -> str:
        docs = list(self.status.get("iteration_documents") or [])
        pat = re.compile(r"^#{2,3}\s+" + re.escape(it_id) + r"(\s|$|[—–:-])", re.M)
        for rel in docs:
            p = self.dir / rel
            try:
                if pat.search(p.read_text(encoding="utf-8")):
                    return rel
            except OSError:
                continue
        return DOC_BY_LETTER.get(it_id[:1], docs[0] if docs else "grok/README.md")

    # ---- decisions_needed --------------------------------------------------
    def decisions_needed(self) -> list[str]:
        found: list[str] = []
        top = self.status.get("decisions_needed")
        if isinstance(top, list) and top:
            found += [f"status.json: {x}" for x in top]
        elif isinstance(top, str) and norm(top) not in {norm(e) for e in EMPTY_DECISION}:
            found.append(f"status.json: {top}")
        md = self.dir / "grok" / "iteration.md"
        if md.is_file():
            text = md.read_text(encoding="utf-8")
            lines = text.splitlines()
            for i, line in enumerate(lines):
                m = re.match(r"^\s*[-*]?\s*\**decisions_needed\**\s*:\s*(.*)$", line, re.I)
                if not m:
                    continue
                items = []
                first = m.group(1).strip()
                if first:
                    items.append(first)
                for nxt in lines[i + 1:]:
                    if re.match(r"^\s*[-*]?\s*\**[A-Za-z_]+\**\s*:", nxt) and not re.match(r"^\s+[-*]", nxt):
                        break
                    if nxt.startswith("#"):
                        break
                    if nxt.strip():
                        items.append(nxt.strip())
                for item in items:
                    clean = item.strip().lstrip("-*").strip().strip("`<>").strip()
                    if clean.lower() in EMPTY_DECISION or clean.startswith("вопросы вне §2"):
                        continue
                    found.append(f"grok/iteration.md: {clean}")
                break
        return found


def die(msg: str, code: int = 2):
    print(json.dumps({"action": "error", "reason": msg}, ensure_ascii=False))
    sys.exit(code)


def out(obj):
    print(json.dumps(obj, ensure_ascii=False))


def cmd_next(plan: Plan, args):
    if args.only:
        it_id = args.only
        if it_id not in plan.order:
            return out({"action": "stop", "kind": "unknown_id", "id": it_id,
                        "reason": f"{it_id} нет в iteration_order"})
        st = plan.state(it_id)
        if not args.ignore_decisions:
            dec = plan.decisions_needed()
            if dec:
                return out({"action": "stop", "kind": "decisions_needed", "id": it_id,
                            "reason": "; ".join(dec)})
        if not args.force:
            if plan.finished(st):
                return out({"action": "stop", "kind": "already_finished", "id": it_id,
                            "reason": f"{it_id} уже {st['status']} (используйте --force)"})
            if plan.is_gate(it_id) and st["status"] == "ready_for_review" and not plan.needs_changes(st):
                return out({"action": "stop", "kind": "review_pending", "id": it_id,
                            "reason": f"{it_id} ждёт review Codex"})
            idx = plan.order.index(it_id)
            for prev in plan.order[:idx]:
                pst = plan.state(prev)
                if plan.is_gate(prev) and not plan.gate_accepted(pst):
                    return out({"action": "stop", "kind": "gate_not_accepted", "id": it_id,
                                "reason": f"review-точка {prev} ещё не принята ({pst['status']}); --force чтобы игнорировать"})
        mode = "fix" if plan.needs_changes(st) else ("resume" if st["status"] in {"in_progress"} else "new")
        if st["status"] in BLOCKED:
            mode = "resume"
        return out({"action": "run", "id": it_id, "mode": mode, "state": st,
                    "doc": plan.iteration_doc(it_id), "gate": plan.is_gate(it_id)})

    for it_id in plan.order:
        st = plan.state(it_id)
        if plan.finished(st):
            continue
        if st["status"] == "invalid_results_json":
            return out({"action": "stop", "kind": "invalid", "id": it_id,
                        "reason": f"grok/results/{it_id}.json не читается как JSON"})
        if st["status"] in BLOCKED:
            return out({"action": "stop", "kind": "blocked", "id": it_id,
                        "reason": f"{it_id} в статусе blocked — нужен внешний вход/решение владельца (см. grok/iteration.md, results/{it_id}.json)"})
        if not args.ignore_decisions:
            dec = plan.decisions_needed()
            if dec:
                return out({"action": "stop", "kind": "decisions_needed", "id": it_id,
                            "reason": "; ".join(dec)})
        if plan.is_gate(it_id):
            if plan.needs_changes(st):
                return out({"action": "run", "id": it_id, "mode": "fix", "state": st,
                            "doc": plan.iteration_doc(it_id), "gate": True})
            if st["status"] == "ready_for_review":
                return out({"action": "stop", "kind": "review_pending", "id": it_id,
                            "reason": f"{it_id} — review-точка в ready_for_review: передайте Codex по grok/review.md; продолжение после accepted"})
        mode = "resume" if st["status"] == "in_progress" else "new"
        return out({"action": "run", "id": it_id, "mode": mode, "state": st,
                    "doc": plan.iteration_doc(it_id), "gate": plan.is_gate(it_id)})
    return out({"action": "finished", "reason": "все итерации iteration_order завершены/приняты"})


def cmd_status(plan: Plan, args):
    out(plan.state(args.id))


def cmd_verify(plan: Plan, args):
    before = json.loads(args.before_json)
    after = plan.state(args.id)
    reasons = []
    if not plan.results_path(args.id).is_file():
        reasons.append(f"нет grok/results/{args.id}.json")
    if (after["status"], after["review"]) == (before.get("status"), before.get("review")):
        reasons.append(f"статус {args.id} не изменился ({after['status']})")
    allowed = {"ready_for_review", "blocked"} | ({"done"} if not plan.is_gate(args.id) else set())
    if after["status"] not in allowed:
        reasons.append(f"неожиданный статус после запуска: {after['status']!r} (ожидалось {sorted(allowed)})")
    if after["review"] in NEEDS_CHANGES:
        reasons.append(f"review {args.id} всё ещё needs_changes")
    if plan.is_gate(args.id) and after["status"] in DONE:
        reasons.append(f"{args.id} — review-точка: Grok не должен ставить себе done")
    out({"ok": not reasons, "reasons": reasons, "after": after})


def cmd_prompt(plan: Plan, args):
    tpl_path = Path(__file__).with_name("prompt.template.md")
    tpl = tpl_path.read_text(encoding="utf-8")
    it_id = args.id
    plan_rel = args.plan_rel
    gate = plan.is_gate(it_id)
    gate_note = ("Это REVIEW-ТОЧКА (README §6): в конце поставь статус ready_for_review, "
                 "подготовь передачу Codex по grok/review.md (base/head SHA, изменённые пути, "
                 "команды с exit и counts, что не запускалось, откат). done себе НЕ ставь."
                 if gate else
                 "Это не review-точка: при успехе статус done, при фактическом отказе внешнего входа — blocked.")
    mode_note = {
        "new": "Итерация ещё не начиналась.",
        "resume": ("Итерация уже начиналась (статус in_progress/blocked) — продолжи с текущего "
                   "состояния HEAD, не дублируй уже сделанные шаги и коммиты."),
        "fix": ("Codex вернул needs_changes. Прочитай findings в grok/iteration.md, status.json и "
                "handoff.md, исправь только их (review.md: не более двух циклов fix→recheck), "
                "перепроверь затронутое и снова поставь ready_for_review; в status.json "
                "iterations.<ID>.review замени needs_changes на \"pending\"."),
    }[args.mode]
    if args.retry_reason:
        mode_note += ("\nПредыдущая попытка оркестратора завершилась неуспешно: "
                      f"{args.retry_reason}. Рабочее дерево могло остаться с незакоммиченными "
                      "изменениями — разберись с ними и доведи цикл до конца.")
    note_path = Path(__file__).with_name("owner-go.md")
    owner_go = ""
    if note_path.is_file():
        body = note_path.read_text(encoding="utf-8").strip()
        if body:
            owner_go = "\n" + body + "\n"
    text = (tpl.replace("{{OWNER_GO}}", owner_go)
               .replace("{{ID}}", it_id)
               .replace("{{PLAN}}", plan_rel)
               .replace("{{DOC}}", f"{plan_rel}/{plan.iteration_doc(it_id)}")
               .replace("{{BRANCH}}", str(plan.status.get("branch") or "feat/edufy-hybrid-2026-10-08"))
               .replace("{{GATE_NOTE}}", gate_note)
               .replace("{{MODE_NOTE}}", mode_note))
    sys.stdout.write(text)


def cmd_table(plan: Plan, args):
    for it_id in plan.order:
        st = plan.state(it_id)
        mark = " [review]" if plan.is_gate(it_id) else ""
        rv = f" review={st['review']}" if st["review"] else ""
        print(f"{it_id:6} {st['status']:18}{rv}{mark}  ({st['source']})")
    dec = plan.decisions_needed()
    if dec:
        print("decisions_needed:")
        for d in dec:
            print(f"  - {d}")
    nxt = plan.status.get("next_iteration")
    if nxt:
        print(f"status.json next_iteration: {nxt}")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--plan-dir", required=True)
    ap.add_argument("--plan-rel", default="plans/2026.10.08-№2-EDUFY-HYBRID")
    sub = ap.add_subparsers(dest="cmd", required=True)
    p = sub.add_parser("next")
    p.add_argument("--only")
    p.add_argument("--force", action="store_true")
    p.add_argument("--ignore-decisions", action="store_true")
    p = sub.add_parser("status")
    p.add_argument("id")
    p = sub.add_parser("verify")
    p.add_argument("id")
    p.add_argument("--before-json", required=True)
    p = sub.add_parser("prompt")
    p.add_argument("id")
    p.add_argument("--mode", choices=["new", "resume", "fix"], default="new")
    p.add_argument("--retry-reason", default="")
    sub.add_parser("table")
    args = ap.parse_args()
    plan = Plan(Path(args.plan_dir))
    {"next": cmd_next, "status": cmd_status, "verify": cmd_verify,
     "prompt": cmd_prompt, "table": cmd_table}[args.cmd](plan, args)


if __name__ == "__main__":
    main()
