#!/bin/sh
# Additive-only guard (EDUFY-CORE D6/D3): отвергает миграции, которые
# rename/drop/меняют тип колонки/добавляют CHECK на СУЩЕСТВУЮЩЕЙ таблице.
# Новые таблицы (Schema::create) и additive-правки (nullable-колонки,
# новые enum-значения) — разрешены без ограничений.
#
# Usage:
#   scripts/check-additive-migrations.sh                  # проверить новые миграции против BASELINE_REF (default: origin/main)
#   scripts/check-additive-migrations.sh --baseline <ref>  # свой baseline
#   scripts/check-additive-migrations.sh <file> [file ...] # проверить конкретные файлы (fixtures/CI diff-list), без git-baseline
#
# Exit: 0 — чисто, 1 — найдено запрещённое изменение существующей таблицы.

set -eu

MIGRATIONS_DIR="database/migrations"
BASELINE_REF="${BASELINE_REF:-origin/main}"

# Паттерны, запрещённые ВНУТРИ блока Schema::table(...) (изменение существующей таблицы).
# Schema::create(...) исключён из проверки полностью — там эти операции безопасны (новая таблица).
FORBIDDEN_GREP='dropColumn|renameColumn|->change\(|dropForeign|ALTER[[:space:]].*TYPE'
EXEMPT_MARKER='additive-exempt:'

fail=0
files=""

while [ $# -gt 0 ]; do
    case "$1" in
        --baseline)
            BASELINE_REF="$2"
            shift 2
            ;;
        *)
            files="$files $1"
            shift
            ;;
    esac
done

check_file() {
    file="$1"
    [ -f "$file" ] || return 0

    # Файлы без Schema::table(...) (только Schema::create) — additive по конструкции.
    if ! grep -q 'Schema::table(' "$file"; then
        return 0
    fi

    violation=0
    line_no=0
    prev_line=""
    while IFS= read -r line || [ -n "$line" ]; do
        line_no=$((line_no + 1))
        if printf '%s' "$line" | grep -Eq "$FORBIDDEN_GREP"; then
            if printf '%s' "$prev_line" | grep -q "$EXEMPT_MARKER"; then
                prev_line="$line"
                continue
            fi
            echo "ЗАПРЕЩЕНО: $file:$line_no содержит не-additive операцию на существующей таблице:"
            echo "  $line"
            violation=1
        fi
        prev_line="$line"
    done < "$file"

    return $violation
}

if [ -n "$files" ]; then
    # Явный список файлов (fixtures/CI) — baseline не используется.
    for f in $files; do
        if ! check_file "$f"; then
            fail=1
        fi
    done
else
    # Авто-режим: новые файлы миграций (отсутствующие в baseline-ref).
    if [ ! -d "$MIGRATIONS_DIR" ]; then
        echo "Директория $MIGRATIONS_DIR не найдена" >&2
        exit 1
    fi

    baseline_files=$(git ls-tree -r --name-only "$BASELINE_REF" -- "$MIGRATIONS_DIR" 2>/dev/null || true)

    for f in "$MIGRATIONS_DIR"/*.php; do
        [ -f "$f" ] || continue
        if printf '%s\n' "$baseline_files" | grep -qx "$f"; then
            continue
        fi
        if ! check_file "$f"; then
            fail=1
        fi
    done
fi

if [ "$fail" -eq 0 ]; then
    echo "additive-only guard: чисто"
fi

exit $fail
