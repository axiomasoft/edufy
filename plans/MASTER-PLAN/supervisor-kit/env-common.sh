#!/usr/bin/env bash
# Shared environment for the Edufy Master Plan Multi-Repo Supervisor Kit.
# Sourced by run-card.sh, run-review.sh, merge-card.sh, and disk-guard.sh.

export EDUFY_ROOT="${EDUFY_ROOT:-/home/vostrikov/projects/edufy}"
export EDUFY_MASTER_PLAN_DIR="${EDUFY_MASTER_PLAN_DIR:-$EDUFY_ROOT/plans/MASTER-PLAN}"
export EDUFY_SUPERVISOR_STATE_DIR="${EDUFY_SUPERVISOR_STATE_DIR:-$HOME/.local/state/edufy-master-supervisor}"
export EDUFY_PRIVATE_LOCAL_ROOT="${EDUFY_PRIVATE_LOCAL_ROOT:-/home/vostrikov/projects/packages}"
export EDUFY_PRIVATE_OFFLINE="${EDUFY_PRIVATE_OFFLINE:-1}"

# Lean, deterministic, target-scoped Cargo build settings (AiFina Pass 2 Lesson #3):
# NEVER set global RUSTFLAGS (breaks proc-macro/cross-target builds); scope strictly to x86_64 Linux!
export CARGO_INCREMENTAL=0
export CARGO_PROFILE_DEV_DEBUG=0
export CARGO_PROFILE_TEST_DEBUG=0
export CARGO_BUILD_JOBS="${CARGO_BUILD_JOBS:-6}"
export RAYON_NUM_THREADS="${RAYON_NUM_THREADS:-4}"
export RUST_TEST_THREADS="${RUST_TEST_THREADS:-4}"
unset RUSTFLAGS
if command -v ld.lld >/dev/null 2>&1; then
  export CARGO_TARGET_X86_64_UNKNOWN_LINUX_GNU_RUSTFLAGS="-C link-arg=-fuse-ld=lld -C link-arg=-Wl,--threads=4"
else
  unset CARGO_TARGET_X86_64_UNKNOWN_LINUX_GNU_RUSTFLAGS
fi

mkdir -p \
  "$EDUFY_SUPERVISOR_STATE_DIR/worktrees" \
  "$EDUFY_SUPERVISOR_STATE_DIR/logs" \
  "$EDUFY_SUPERVISOR_STATE_DIR/review-inputs"
