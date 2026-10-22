#!/usr/bin/env bash
# Cheap migration up/down/up check before full suites: runs only *MigrationTest of a module (apply/rollback/apply).
# usage: helper/tools/mig-check.sh <svc> <Module> [suite=integration]
set -euo pipefail
exec tools/bin/suite "$1" "$2" "${3:-integration}" --filter='MigrationTest'
