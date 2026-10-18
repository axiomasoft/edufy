#!/usr/bin/env bash
# Гейт сохранности: ни один файл дизайн-канона Edufy v2 (планы EDUFY-2 / EDUFY-SCHOOL + docs/)
# не должен исчезнуть при слиянии планов, архивации и greenfield-сбросе.
#
# Манифест снят 2026-08-06 ДО начала работ; точный исторический снимок:
# scripts/fixtures/legacy-canon/MANIFEST.sha256 (156 исходных записей, без repin).
#
# Вердикты по каждому файлу манифеста:
#   OK       — на месте, содержимое не менялось
#   CHANGED  — на месте, содержимое правилось (штатно: канон правится по находкам аудита)
#   MOVED    — переехал, содержимое побайтно то же (штатно: архивация/синк в docs/)
#   RENAMED  — файла нет по старому пути, найден файл с тем же именем в другом месте (проверить руками)
#   MISSING  — ФАЙЛ ПОТЕРЯН (красный: exit 1)
#
# Использование: scripts/check-carry-forward.sh [путь-к-манифесту]

set -u

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MANIFEST="${1:-$REPO_ROOT/scripts/fixtures/legacy-canon/MANIFEST.sha256}"

[ -f "$MANIFEST" ] || { echo "манифест не найден: $MANIFEST" >&2; exit 2; }
cd "$REPO_ROOT" || exit 2

# Индекс текущего состояния: sha256 и имена всех файлов в зонах поиска.
INDEX="$(mktemp)"
trap 'rm -f "$INDEX"' EXIT
find plans docs -type f -print0 2>/dev/null | xargs -0 sha256sum > "$INDEX" 2>/dev/null

ok=0; changed=0; moved=0; renamed=0; missing=0

while IFS= read -r line; do
    sum="${line%% *}"
    path="${line#* }"
    path="${path# }"

    if [ -f "$path" ]; then
        cur="$(sha256sum "$path" | cut -d' ' -f1)"
        if [ "$cur" = "$sum" ]; then
            ok=$((ok + 1))
        else
            changed=$((changed + 1))
            echo "CHANGED  $path"
        fi
        continue
    fi

    # Файла нет по старому пути — ищем побайтную копию где угодно в plans/ и docs/.
    newpath="$(grep -m1 "^$sum  " "$INDEX" | cut -d' ' -f3-)"
    if [ -n "$newpath" ]; then
        moved=$((moved + 1))
        echo "MOVED    $path -> $newpath"
        continue
    fi

    # Побайтной копии нет — ищем по имени файла (переехал + правился).
    base="$(basename "$path")"
    base_esc="$(printf '%s' "$base" | sed 's/[.[\*^$()+?{}|]/\\&/g')"
    cand="$(awk '{ $1=""; sub(/^ +/,""); print }' "$INDEX" | grep -m1 -E "/${base_esc}\$")"
    if [ -n "$cand" ]; then
        renamed=$((renamed + 1))
        echo "RENAMED  $path -> $cand  (содержимое отличается — сверить вручную)"
        continue
    fi

    missing=$((missing + 1))
    echo "MISSING  $path"
done < "$MANIFEST"

total=$((ok + changed + moved + renamed + missing))
echo "---"
echo "всего в манифесте: $total · OK $ok · CHANGED $changed · MOVED $moved · RENAMED $renamed · MISSING $missing"

if [ "$missing" -gt 0 ]; then
    echo "RED: потеряно файлов — $missing. Восстановить из git (git log --diff-filter=D --name-only) до продолжения работ."
    exit 1
fi

echo "GREEN: ни один файл канона не потерян."
exit 0
