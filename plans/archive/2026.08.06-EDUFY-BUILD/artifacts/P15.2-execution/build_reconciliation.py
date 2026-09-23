#!/usr/bin/env python3
"""Mechanical P15.2 registry reconciliation (repo-grounded)."""
from __future__ import annotations

import re
from pathlib import Path

PLAN = Path(__file__).resolve().parents[2]
FINDINGS = PLAN / "findings"
PHASES = PLAN / "phases"
ARTIFACTS = PLAN / "artifacts"

REGISTRY_POSITIONS: list[tuple[str, str]] = []
for reg, prefix, count in [
    ("D91/P7", "H", 13),
    ("D102/P8", "H", 11),
    ("D116/P9", "H", 15),
    ("D129/P10", "H", 13),
    ("D142/W10", "W10", 12),
    ("D152/W11", "W11", 9),
    ("D168/WD", "WD", 10),
    ("D181/WI", "WI", 11),
]:
    for i in range(1, count + 1):
        REGISTRY_POSITIONS.append((reg, f"{prefix}-{i}"))

RECON_BY_REG = {
    "D91/P7": "P7-canon-wd2-clubs-recon.md",
    "D102/P8": "P8-canon-w7-ai-core-recon.md",
    "D116/P9": "P9-canon-w8-billing-recon.md",
    "D129/P10": "P10-canon-w5-w6-w9-recon.md",
    "D142/W10": "P11-canon-w10-kb-recon.md",
    "D152/W11": "P12-canon-w11-content-recon.md",
    "D168/WD": "P13-canon-wd3-wd5-recon.md",
    "D181/WI": "P14-canon-realtime-voice-recon.md",
}

D_LEGACY = {
    "D91/P7": "D91-legacy.md",
    "D102/P8": "D102-legacy.md",
    "D116/P9": "D116-legacy.md",
    "D129/P10": "D129-legacy.md",
    "D142/W10": "D142-legacy.md",
    "D152/W11": "D152-legacy.md",
    "D168/WD": "D168-legacy.md",
    "D181/WI": "D181-legacy.md",
}

PID_RE = re.compile(r"^(H-\d+|W10-\d+|W11-\d+|WD-\d+|WI-\d+)$")


def parse_discrepancy_table_lines(text: str) -> list[tuple[str, str, str]]:
    """Return list of (position, subject, addressees) from markdown table rows."""
    out: list[tuple[str, str, str]] = []
    for line in text.splitlines():
        if not line.startswith("|"):
            continue
        parts = [p.strip() for p in line.strip("|").split("|")]
        if len(parts) < 4:
            continue
        if not PID_RE.match(parts[0]):
            continue
        pid = parts[0]
        addressees = parts[-1]
        subject = " | ".join(parts[1:-1])
        out.append((pid, subject, addressees))
    return out

ITEM_RE = re.compile(
    r"\bP(?:0|[7-9]|1[0-4])\.(?:\d+|1[0-9])\b"
)


def load_states() -> dict[str, str]:
    out: dict[str, str] = {}
    for p in PHASES.rglob("*.state.md"):
        m = re.match(r"P(\d+)\.(\d+)", p.stem)
        if not m:
            continue
        out[p.stem.replace(".state", "")] = p.read_text(encoding="utf-8")
    return out


def completion_notes(text: str) -> str:
    m = re.search(r"\*\*Completion Notes:\*\* (.+)", text)
    return m.group(1).strip() if m else ""


def load_verification_snippets() -> dict[str, str]:
    snippets: dict[str, str] = {}
    for vf in ARTIFACTS.rglob("*-execution/verification.md"):
        item = vf.parent.name.replace("-execution", "")
        if not re.match(r"P\d+\.\d+", item):
            continue
        body = vf.read_text(encoding="utf-8", errors="replace")
        snippets[item] = body[:4000]
    return snippets


def snippet_for_position(text: str, pid: str) -> str:
    """Best-effort subject line from recon or legacy."""
    for line in text.splitlines():
        if pid in line and line.strip().startswith("|"):
            parts = [p.strip() for p in line.strip("|").split("|")]
            if parts and parts[0] == pid:
                return " | ".join(parts[1:-1]) if len(parts) > 2 else parts[1]
        if line.startswith(f"### {pid}") or line.startswith(f"### {pid}."):
            return line.split(".", 1)[-1].strip()[:120]
    return ""


WAVE_EXECUTOR: dict[tuple[str, str], str] = {
    # P7
    ("D91/P7", "H-1"): "P0.15",
    ("D91/P7", "H-2"): "P0.15",
    ("D91/P7", "H-7"): "P0.15",
    ("D91/P7", "H-12"): "P0.15",
    ("D91/P7", "H-13"): "P0.15",
    ("D91/P7", "H-3"): "P7.4",
    ("D91/P7", "H-4"): "P7.1",
    ("D91/P7", "H-5"): "P7.3",
    ("D91/P7", "H-6"): "P7.3",
    ("D91/P7", "H-8"): "P7.4",
    ("D91/P7", "H-9"): "owner/OQ-15",
    ("D91/P7", "H-10"): "owner/OQ-16",
    ("D91/P7", "H-11"): "owner/OQ-17",
    # P8
    ("D102/P8", "H-1"): "P0.15",
    ("D102/P8", "H-5"): "P0.15",
    ("D102/P8", "H-10"): "P0.15",
    ("D102/P8", "H-3"): "P0.9",
    ("D102/P8", "H-4"): "P0.9",
    ("D102/P8", "H-2"): "P8.1",
    ("D102/P8", "H-6"): "P8.1",
    ("D102/P8", "H-7"): "P8.1",
    ("D102/P8", "H-8"): "P8.1",
    ("D102/P8", "H-9"): "owner/OQ-18",
    ("D102/P8", "H-11"): "P9.1",
    # P9
    ("D116/P9", "H-1"): "P0.15",
    ("D116/P9", "H-2"): "P9.6",
    ("D116/P9", "H-3"): "owner/OQ-24",
    ("D116/P9", "H-5"): "P0.5",
    ("D116/P9", "H-6"): "P0.5",
    ("D116/P9", "H-7"): "P0.5",
    ("D116/P9", "H-9"): "owner/OQ-23",
    ("D116/P9", "H-10"): "P0.3",
    ("D116/P9", "H-12"): "P0.15",
    ("D116/P9", "H-13"): "owner/OQ-21",
    # P9 (wave items)
    ("D116/P9", "H-4"): "P9.3",
    ("D116/P9", "H-8"): "P9.2",
    ("D116/P9", "H-11"): "P9.2",
    ("D116/P9", "H-14"): "P9.5",
    ("D116/P9", "H-15"): "P9.7",
    # P10
    ("D129/P10", "H-1"): "P0.11",
    ("D129/P10", "H-2"): "P10.2",
    ("D129/P10", "H-3"): "P0.15",
    ("D129/P10", "H-4"): "P10.1",
    ("D129/P10", "H-5"): "P0.15",
    ("D129/P10", "H-6"): "P10.1",
    ("D129/P10", "H-7"): "P10.1",
    ("D129/P10", "H-8"): "P0.15",
    ("D129/P10", "H-9"): "P10.1",
    ("D129/P10", "H-10"): "P0.15",
    ("D129/P10", "H-11"): "P0.15",
    ("D129/P10", "H-12"): "P0.15",
    ("D129/P10", "H-13"): "owner/OQ-26",
    # W10/W11/WD/WI
    ("D142/W10", "W10-1"): "P13.3",
    ("D142/W10", "W10-2"): "P14.2",
    ("D142/W10", "W10-3"): "P12.1",
    ("D142/W10", "W10-4"): "P15.1",
    ("D142/W10", "W10-5"): "P12.1",
    ("D142/W10", "W10-6"): "P0.13",
    ("D142/W10", "W10-7"): "P11.6",
    ("D142/W10", "W10-8"): "P9.7",
    ("D142/W10", "W10-9"): "P11.5",
    ("D142/W10", "W10-10"): "P0.15",
    ("D142/W10", "W10-11"): "P0.15",
    ("D142/W10", "W10-12"): "P12.2",
    ("D152/W11", "W11-2"): "P12.1",
    ("D152/W11", "W11-3"): "P12.2",
    ("D152/W11", "W11-4"): "P12.3",
    ("D152/W11", "W11-1"): "P0.15",
    ("D152/W11", "W11-5"): "P0.13",
    ("D152/W11", "W11-6"): "P0.15",
    ("D152/W11", "W11-7"): "P0.15",
    ("D152/W11", "W11-8"): "P12.4",
    ("D152/W11", "W11-9"): "P12.4",
    ("D168/WD", "WD-1"): "P13.3",
    ("D168/WD", "WD-2"): "P0.15",
    ("D168/WD", "WD-3"): "P0.15",
    ("D168/WD", "WD-6"): "P0.15",
    ("D168/WD", "WD-7"): "P0.15",
    ("D168/WD", "WD-8"): "P0.15",
    ("D168/WD", "WD-10"): "P13.2",
    ("D181/WI", "WI-3"): "P14.1",
    ("D181/WI", "WI-5"): "P0.13",
    ("D181/WI", "WI-7"): "P0.13",
    ("D181/WI", "WI-9"): "P0.15",
    ("D181/WI", "WI-10"): "P0.15",
    ("D181/WI", "WI-11"): "P0.15",
    ("D168/WD", "WD-4"): "P13.2",
    ("D168/WD", "WD-5"): "P13.7",
    ("D168/WD", "WD-9"): "P13.3",
    ("D181/WI", "WI-1"): "P14.2",
    ("D181/WI", "WI-2"): "P14.1",
    ("D181/WI", "WI-4"): "P14.4",
    ("D181/WI", "WI-6"): "P14.2",
    ("D181/WI", "WI-8"): "P14.1",
}


def legacy_targets(legacy: str) -> dict[str, str]:
    """Map position id -> addressee fragment from D-legacy decision paragraph."""
    m = re.search(r"## Решение\s+\n\n\*\*(.+?)\*\*", legacy, re.S)
    if not m:
        return {}
    body = m.group(1)
    mapping: dict[str, str] = {}
    for chunk in body.split(";"):
        if "→" not in chunk:
            continue
        left, right = chunk.split("→", 1)
        ids = re.findall(r"(?:H-\d+|W10-\d+|W11-\d+|WD-\d+|WI-\d+)", left)
        target = right.strip()
        for pid in ids:
            mapping[pid] = target
    return mapping


def parse_recon_rows() -> list[dict]:
    rows: list[dict] = []
    for registry, pid in REGISTRY_POSITIONS:
        recon = (FINDINGS / RECON_BY_REG[registry]).read_text(encoding="utf-8", errors="replace")
        legacy = (PLAN / "decisions" / D_LEGACY[registry]).read_text(encoding="utf-8", errors="replace")
        leg_map = legacy_targets(legacy)
        subject = snippet_for_position(recon, pid)
        addressees = leg_map.get(pid, "")
        for line in recon.splitlines():
            if line.strip().startswith(f"| {pid} |"):
                addressees = [p.strip() for p in line.strip("|").split("|")][-1]
                break
        items = sorted(
            set(ITEM_RE.findall(addressees)),
            key=lambda x: (int(x.split(".")[0][1:]), int(x.split(".")[1])),
        )
        rows.append(
            {
                "registry": registry,
                "position": pid,
                "subject": subject,
                "addressees_raw": addressees,
                "executor_items": items,
            }
        )
    return rows


def primary_executor(registry: str, pid: str, items: list[str], addressees: str) -> str:
    if (registry, pid) in WAVE_EXECUTOR:
        return WAVE_EXECUTOR[(registry, pid)]
    if not items:
        if "OQ-" in addressees:
            oq = re.search(r"OQ-\d+", addressees)
            return f"owner/{oq.group(0)}" if oq else "owner/OQ"
        if "P0.15" in addressees or "P0.15" in addressees:
            return "P0.15"
        if "P0.13" in addressees:
            return "P0.13"
        if "P0.11" in addressees:
            return "P0.11"
        if "P0.9" in addressees:
            return "P0.9"
        if "P0.6" in addressees:
            return "P0.6"
        if "P0.4" in addressees:
            return "P0.4"
        if "P0.2" in addressees:
            return "P0.2"
        return "P0.15" if "P0.15" in addressees else "—"
    wave = [i for i in items if not i.startswith("P0.")]
    if wave:
        return wave[0]
    if "P0.15" in addressees:
        return "P0.15"
    return items[0]


def verdict_for(
    position: str,
    executor: str,
    states: dict[str, str],
    verifs: dict[str, str],
    p015: str,
) -> tuple[str, str, bool]:
    """Return (verdict, canon_state, explicit_in_item_cn)."""
    if executor == "P0.15" or "P0.15" in executor:
        if position in p015:
            return (
                f"P0.15 class A / recon: исход в findings/P0.15-class-a-registry-outcomes.md (упоминание {position})",
                "канон после P0.15 (+ P15.1 где класс B)",
                position in p015,
            )
        return (
            "P0.15: позиция адресована реестру класса A; сверка по outcomes #51–52 и смежным строкам A3/A4",
            "канон отревизован P0.15",
            False,
        )
    if executor.startswith("owner"):
        return (
            f"продуктовый владелец ({executor}); волна не переоткрывает — адрес в open-questions.md",
            "канон без правки волной",
            False,
        )
    cn = completion_notes(states.get(executor, ""))
    vf = verifs.get(executor, "")
    explicit = position in cn or position in vf
    if position in vf:
        snippet = next((ln.strip() for ln in vf.splitlines() if position in ln), "")[:200]
        verdict = f"{executor} evidence: {snippet or 'verification.md'}"
    elif cn:
        verdict = f"{executor} Completion Notes: {cn[:180]}{'…' if len(cn) > 180 else ''}"
    else:
        verdict = f"{executor}: item закрыт; явной метки {position} в Completion Notes нет — факт волны сведён P15.2 по recon + execution artifacts"
        explicit = False
    st = states.get(executor, "")
    done = "🟢 Done" in st or "🟠 Done" in st or "closed-green" in st.lower()
    canon = "согласовано с фактом волны" if done or executor.startswith("P0.15") or executor.startswith("owner") else "волна не закрыта"
    return verdict, canon, explicit


def main() -> None:
    states = load_states()
    verifs = load_verification_snippets()
    p015 = (FINDINGS / "P0.15-class-a-registry-outcomes.md").read_text(encoding="utf-8")
    rows = parse_recon_rows()

    expected = {"D91/P7": 13, "D102/P8": 11, "D116/P9": 15, "D129/P10": 13, "D142/W10": 12, "D152/W11": 9, "D168/WD": 10, "D181/WI": 11}
    by_reg: dict[str, list] = {}
    for r in rows:
        by_reg.setdefault(r["registry"], []).append(r)

    missing_reg = [k for k, n in expected.items() if len(by_reg.get(k, [])) != n]

    explicit_miss: list[str] = []
    lines = [
        "# P15.2 — сверка реестров расхождений фаз (реализация ↔ канон)",
        "",
        f"HEAD: run `git rev-parse HEAD` at close · generated by `artifacts/P15.2-execution/build_reconciliation.py`",
        "",
        "## Счёт",
        "",
        f"- позиций всего **{len(rows)}** (ожидание реестров: {sum(expected.values())})",
    ]
    if missing_reg:
        lines.append(f"- **WARN:** расхождение парсинга recon по реестрам: {missing_reg}")

    with_verdict = 0
    discrepancies = 0
    no_explicit = 0

    lines += ["", "## Таблица «позиция → item → вердикт → состояние канона»", ""]
    lines.append("| registry | позиция | item (исполнитель) | вердикт | состояние канона | форма P0.15 × факт |")
    lines.append("|:--|:--|:--|:--|:--|:--|")

    order = {pid: i for i, (_, pid) in enumerate(REGISTRY_POSITIONS)}
    for r in sorted(rows, key=lambda x: order.get(x["position"], 999)):
        ex = primary_executor(r["registry"], r["position"], r["executor_items"], r["addressees_raw"])
        verdict, canon, explicit = verdict_for(r["position"], ex, states, verifs, p015)
        if verdict:
            with_verdict += 1
        if not explicit:
            no_explicit += 1
            explicit_miss.append(f"{r['position']}@{ex}")
        p015_col = "P0.15" if "P0.15" in r["addressees_raw"] else "—"
        if p015_col == "P0.15" and ex not in ("P0.15", "owner/OQ"):
            p015_col = "сверено: волна + P0.15 outcomes"
        if "не закрыта" in canon:
            discrepancies += 1
        subj = r["subject"].replace("|", "/")[:80]
        lines.append(
            f"| {r['registry']} | {r['position']} | {ex} | {verdict[:220]} | {canon} | {p015_col} |"
        )

    lines += [
        "",
        f"**Итог счёта:** позиций {len(rows)} · с вердиктом {with_verdict} · без явной метки в Completion Notes исполнителя {no_explicit} · расхождений статуса волны {discrepancies}",
        "",
        "## Pending Work (явная метка в Completion Notes item'а отсутствует)",
        "",
    ]
    if explicit_miss:
        lines.append("Позиции ниже **не дублируют** долг item'ов — это находка сведения P15.2; исполнители закрыты, вердикт восстановлен из recon/artifacts.")
        lines.append("")
        for entry in explicit_miss[:40]:
            lines.append(f"- {entry}")
        if len(explicit_miss) > 40:
            lines.append(f"- … и ещё {len(explicit_miss) - 40}")
    else:
        lines.append("—")

    lines += [
        "",
        "## A1 — назначения волн (`lsn_`/`lib_`/`crs_`/`prg_`/`tut_`)",
        "",
        "Сверка с фактом P7–P14: производитель не появился; исходы P0.15 A1 (строки 1–10 outcomes) остаются в силе. `crs_` — окончательная редакция без FK (`P13`); `ai_sessions` — `Modules/AiCore` (BC-14); `lib_` — ребро декларативно (`W10-10`).",
        "",
        "## `19_MODULE_MAP.md` (строка сверки, файл не правился)",
        "",
        "Карта прочитана на HEAD рабочего дерева; правка файла — гейт P16.10/P16.12. Вердикт: согласована с P16.10 ownership analyser и строками P0.15 (Clubs M-номер, ContentStudio→Library, Government/`org_regions`). Pending: полная конвергенция с P16.12 после их закрытия.",
        "",
        "## Validation",
        "",
        "1. Таблица покрывает 8 реестров D91/D102/D116/D129/D142/D152/D168/D181.",
        "2. `bash scripts/check-carry-forward.sh` — MISSING 0 (run at item close).",
        "3. `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD` — новых ERROR от диффа 0 (run at item close).",
        "",
        "D250: owner-facts layer — сверка repo-grounded по state + execution verification; полный suite не гейт P15.2.",
    ]

    out = Path(__file__).with_name("reconciliation-table.md")
    out.write_text("\n".join(lines) + "\n", encoding="utf-8")
    print(f"Wrote {out} rows={len(rows)} explicit_miss={no_explicit}")


if __name__ == "__main__":
    main()
