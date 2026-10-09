#!/usr/bin/env bash
# One acceptance entry for a plan item: preflight, its test files, scoped Pint,
# scoped PHPStan, and Deptrac. Prints each step's exit code.
# A Pest process that exits non-zero with 0 failed, 0 errors and 0 risky is
# HARNESS_EXIT, not a product failure.
set -u

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

item="${1:-}"
if [[ ! "$item" =~ ^P[0-9]+\.[0-9]+$ ]]; then
  echo "usage: scripts/accept-item.sh <item>" >&2
  exit 2
fi

plan="$(sed -n 's/^\*\*Active:\*\* //p' plans/ACTIVE.md | head -1)"
phase="${item%%.*}"
card="plans/${plan}/phases/${phase}/${item}.md"
if [[ ! -f "$card" ]]; then
  echo "card not found: $card" >&2
  exit 2
fi

file_dir="$(mktemp -d)"
python3 - "$card" "$file_dir" <<'PY'
import pathlib, re, sys
card, destination = sys.argv[1], sys.argv[2]
text = pathlib.Path(card).read_text(encoding="utf-8")
files = re.search(r"\*\*Files:\*\*(.*?)\*\*Required Reads:\*\*", text, re.S)
body = files.group(1) if files else ""
tests, modules = [], []
for raw in re.split(r"[·\n]", body):
    raw = raw.strip().strip("`")
    if not raw:
        continue
    match = re.fullmatch(r"(.*/)\{([^{}]+)\}(\.[A-Za-z0-9]+)", raw)
    expanded = [match.group(1) + name + match.group(3) for name in match.group(2).split(",")] if match else [raw]
    for token in expanded:
        path = pathlib.Path(token)
        if not path.is_file() or path.suffix != ".php":
            continue
        if token.startswith("tests/") or (token.startswith("modules/") and "/tests/" in token):
            tests.append(str(path))
        elif token.startswith("modules/"):
            modules.append(str(path))
root = pathlib.Path(destination)
root.joinpath("tests").write_text("\n".join(dict.fromkeys(tests)), encoding="utf-8")
root.joinpath("modules").write_text("\n".join(dict.fromkeys(modules)), encoding="utf-8")
PY
readarray -t test_files < "$file_dir/tests"
readarray -t module_files < "$file_dir/modules"
rm -rf "$file_dir"

echo "item=$item card=$card"
product=0

set +e
make test-preflight >/tmp/accept-item-preflight.out 2>&1
preflight=$?
set -e
echo "test-preflight exit=$preflight"
if [[ "$preflight" -ne 0 ]]; then
  product=$preflight
  tail -20 /tmp/accept-item-preflight.out
fi

if [[ "${#test_files[@]}" -eq 0 ]]; then
  echo "pest exit=0 failed=0 errors=0 risky=0"
else
  set +e
  php vendor/bin/pest "${test_files[@]}" >/tmp/accept-item-pest.out 2>&1
  pest_exit=$?
  set -e
  read -r failed errors risky < <(python3 - <<'PY'
import json, re
text = open("/tmp/accept-item-pest.out", encoding="utf-8", errors="replace").read()
failed = errors = risky = None
for line in text.splitlines():
    stripped = line.strip()
    if not stripped.startswith("{"):
        continue
    try:
        data = json.loads(stripped)
    except json.JSONDecodeError:
        continue
    if data.get("tool") == "pest" or "passed" in data:
        failed = int(data.get("failed") or 0)
        errors = int(data.get("errors") or 0)
        risky = int(data.get("risky") or 0)
if failed is None:
    failed_match = re.search(r"(\d+) failed", text)
    error_match = re.search(r"(\d+) errors?", text)
    risky_match = re.search(r"(\d+) risky", text)
    if failed_match:
        failed = int(failed_match.group(1))
    elif re.search(r"\d+ passed", text):
        failed = 0
    else:
        failed = -1
    errors = int(error_match.group(1)) if error_match else (0 if failed == 0 else -1)
    risky = int(risky_match.group(1)) if risky_match else 0
print(failed, errors, 0 if risky is None else risky)
PY
)
  label=""
  if [[ "$pest_exit" -ne 0 && "$failed" -eq 0 && "$errors" -eq 0 && "$risky" -eq 0 ]]; then
    label=" HARNESS_EXIT"
  elif [[ "$pest_exit" -ne 0 ]]; then
    product=$pest_exit
    tail -40 /tmp/accept-item-pest.out
  fi
  echo "pest exit=${pest_exit}${label} failed=$failed errors=$errors risky=$risky"
fi

pint_exit=0
if [[ "${#module_files[@]}" -gt 0 || "${#test_files[@]}" -gt 0 ]]; then
  set +e
  vendor/bin/pint --test "${module_files[@]}" "${test_files[@]}" >/tmp/accept-item-pint.out 2>&1
  pint_exit=$?
  set -e
fi
echo "pint exit=$pint_exit"
if [[ "$pint_exit" -ne 0 ]]; then
  product=$pint_exit
  tail -20 /tmp/accept-item-pint.out
fi

phpstan_exit=0
if [[ "${#module_files[@]}" -gt 0 ]]; then
  set +e
  vendor/bin/phpstan analyse --no-progress --memory-limit=1G "${module_files[@]}" >/tmp/accept-item-phpstan.out 2>&1
  phpstan_exit=$?
  set -e
fi
echo "phpstan exit=$phpstan_exit"
if [[ "$phpstan_exit" -ne 0 ]]; then
  product=$phpstan_exit
  tail -30 /tmp/accept-item-phpstan.out
fi

set +e
vendor/bin/deptrac analyse --fail-on-uncovered >/tmp/accept-item-deptrac.out 2>&1
deptrac_exit=$?
set -e
echo "deptrac exit=$deptrac_exit"
if [[ "$deptrac_exit" -ne 0 ]]; then
  product=$deptrac_exit
  tail -20 /tmp/accept-item-deptrac.out
fi

echo "accept exit=$product"
exit "$product"
