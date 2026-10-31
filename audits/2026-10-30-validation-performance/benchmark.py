#!/usr/bin/env python3
"""Bounded measurement of canonical commands, not a test runner or verdict cache."""
import argparse
import json
import os
from pathlib import Path
import re
import shlex
import signal
import subprocess
import time

from measurement import SCHEMA, ResultCapture, exclusive_json, runtime_identity, source_manifest, validate_tuples

ROOT = Path(__file__).resolve().parents[2]
AUDIT = Path(__file__).resolve().parent


def schedule(workload, rounds):
    if not 1 <= rounds <= 3:
        raise ValueError('rounds must be 1..3')
    if workload != 'paired':
        return [(index, workload) for index in range(rounds)]
    return [(index, arm) for index in range(rounds)
            for arm in (['serial', 'batch'] if index % 2 == 0 else ['batch', 'serial'])]


def environment(timing):
    env = dict(os.environ)
    env.setdefault('EDUFY_TOOLS_UID', str(os.getuid()))
    env.setdefault('EDUFY_TOOLS_GID', str(os.getgid()))
    env.update(COMPOSE_DISABLE_ENV_FILE='1', EDUFY_HEAVY_LOCK_TIMEOUT='5', EDUFY_TIMING_FILE=str(timing))
    return env


def command(workload, tuples, batch_file, project):
    if workload == 'static':
        return ['bash', '-c', 'set -euo pipefail; ROOT=$PWD; source tools/bin/lib/heavy-run.sh; '
                'source tools/bin/lib/timing.sh; id=$(timing_start static); export EDUFY_TIMING_PARENT=$id; '
                'trap \'rc=$?; timed cleanup.compose docker compose -f docker/compose.tools.yaml -p "$1" down -v --remove-orphans; '
                'timing_end "$id" "$rc"; exit "$rc"\' EXIT; heavy_lock; '
                'timed container.static-negative docker compose -f docker/compose.tools.yaml -p "$1" '
                'run --rm --no-deps -T --entrypoint bash tools tools/tests/workspace-negatives.sh', 'benchmark', project]
    if workload == 'batch':
        return ['tools/bin/suite', '--batch', str(batch_file)]
    commands = [['tools/bin/suite', item['service'], item['module'], item['suite'],
                 *(['--filter=' + item['filter']] if 'filter' in item else [])] for item in tuples]
    if workload == 'pgsql':
        return commands[0]
    return ['bash', '-c', 'rc=0; ' + '; '.join(shlex.join(item) + ' || rc=$?' for item in commands) + '; exit "$rc"']


def run_sample(root, evidence, series, workload, index, rounds, tuples, batch_file, deadline, attempt_timeout=120):
    measurement_start = time.monotonic()
    if not 0 < attempt_timeout <= 120:
        raise ValueError('attempt timeout must be at most 120 seconds')
    name = f'{series}-{workload}-{index}'
    timing = evidence / (name + '.timing.jsonl')
    artifacts = evidence / (name + '.artifacts')
    sample_path = evidence / (name + '.json')
    if any(path.exists() for path in [timing, artifacts, sample_path, evidence / (name + '.log')]):
        raise ValueError('refusing to overwrite evidence: ' + name)
    if deadline - time.monotonic() < attempt_timeout:
        raise ValueError('experiment budget exhausted before another complete bounded attempt')
    artifacts.mkdir()
    timing.touch(exist_ok=False)
    before = source_manifest(root, tuples, batch_file)
    exclusive_json(artifacts / 'inputs-before.json', before)
    cmd = command(workload, tuples, batch_file, f'edufy-bench-{os.getpid()}-{index}')
    # Compose mounts the workspace at /app; a host-absolute timing path is not valid there.
    env = environment(timing.relative_to(root))
    wall, mono = time.time(), time.monotonic()
    capture = ResultCapture(root, timing, artifacts)
    timed_out = interrupted = False
    process = None
    rc = 1
    error = None
    identity_before = identity_after = None
    try:
        identity_before = runtime_identity(root, env, any(item['suite'] != 'unit' for item in tuples))
        with (evidence / (name + '.log')).open('x') as log:
            process = subprocess.Popen(cmd, cwd=root, env=env, stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
            grace = min(5, attempt_timeout / 10)
            while process.poll() is None and time.monotonic() - mono < attempt_timeout - grace:
                capture.poll()
                time.sleep(0.05)
            if process.poll() is None:
                timed_out = True
                os.killpg(process.pid, signal.SIGTERM)
                try:
                    process.wait(timeout=max(0.01, min(5, attempt_timeout - (time.monotonic() - mono))))
                except subprocess.TimeoutExpired:
                    os.killpg(process.pid, signal.SIGKILL)
                    process.wait()
            rc = 124 if timed_out else process.wait()
    except KeyboardInterrupt:
        interrupted = True
        rc = 130
        if process is not None and process.poll() is None:
            os.killpg(process.pid, signal.SIGTERM)
            try:
                process.wait(timeout=max(0.01, min(5, attempt_timeout - (time.monotonic() - mono))))
            except subprocess.TimeoutExpired:
                os.killpg(process.pid, signal.SIGKILL)
                process.wait()
    except (OSError, ValueError) as failure:
        error = type(failure).__name__
    finally:
        if process is not None and process.poll() is None:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait()
        command_elapsed = time.monotonic() - mono
        try:
            capture.poll()
        except (OSError, ValueError):
            capture.errors.append('cannot retain canonical results')
        try:
            after = source_manifest(root, tuples, batch_file)
            exclusive_json(artifacts / 'inputs-after.json', after)
        except (OSError, ValueError):
            after = None
            error = 'InputManifestError'
        try:
            if identity_before is not None:
                identity_after = runtime_identity(root, env, any(item['suite'] != 'unit' for item in tuples))
        except (OSError, ValueError):
            error = 'RuntimeIdentityError'
        row = {'schema': SCHEMA, 'series': series, 'variant': series, 'workload': workload,
               'sample_index': index, 'expected_samples': rounds,
               'cache_state': 'cold-project-warm-host' if index == 0 else f'warm-{index}',
               'cache_note': 'Fresh run-owned project per attempt; host image/vendor/download caches retained; no shared cache reset.',
               'command': cmd, 'wall_started': wall, 'elapsed_s': command_elapsed,
               'measurement_elapsed_s': time.monotonic() - measurement_start, 'exit': rc,
               'timeout': timed_out, 'interrupted': interrupted, 'timing': timing.name,
               'artifact_directory': artifacts.name, 'canonical_results': list(capture.records.values()),
               'capture_errors': sorted(set(capture.errors)), 'error': error, 'tuples': tuples,
               'stop_reason': 'timeout' if timed_out else 'interrupted' if interrupted else 'measurement-error' if error else 'command-exit',
               'inputs_before': before, 'inputs_after': after, 'inputs_unchanged': before == after,
               'runtime_before': identity_before, 'runtime_after': identity_after,
               'runtime_unchanged': identity_before is not None and identity_before == identity_after}
        exclusive_json(sample_path, row)
    print(json.dumps({'sample': str(sample_path), 'elapsed_s': row['elapsed_s'], 'exit': row['exit'],
                      'timeout': row['timeout'], 'error': row['error'], 'inputs_unchanged': row['inputs_unchanged'],
                      'runtime_unchanged': row['runtime_unchanged'],
                      'canonical_results': len(row['canonical_results']), 'artifacts': str(artifacts)}), flush=True)
    return row


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('series')
    parser.add_argument('workload', choices=['static', 'pgsql', 'serial', 'batch', 'paired'])
    parser.add_argument('--batch-file', type=Path, default=AUDIT / 'billing-batch.json')
    parser.add_argument('--evidence-dir', type=Path, default=AUDIT / 'evidence', help='directory within the shared workspace')
    parser.add_argument('--rounds', type=int, choices=range(1, 4), default=3)
    args = parser.parse_args(argv)
    def interrupted(_signal, _frame):
        raise KeyboardInterrupt
    signal.signal(signal.SIGTERM, interrupted)
    signal.signal(signal.SIGHUP, interrupted)
    if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,100}', args.series):
        parser.error('series must be a simple evidence name')
    batch_file = args.batch_file.resolve()
    tuples = [] if args.workload == 'static' else validate_tuples(json.loads(batch_file.read_text()))
    if args.workload == 'pgsql':
        tuples = tuples[:1]
    evidence = args.evidence_dir.resolve()
    if not evidence.is_relative_to(ROOT):
        parser.error('evidence directory must be within the Compose-shared workspace')
    evidence.mkdir(parents=True, exist_ok=True)
    plan = schedule(args.workload, args.rounds)
    for index, workload in plan:
        name = f'{args.series}-{workload}-{index}'
        if any((evidence / (name + suffix)).exists() for suffix in ['.json', '.log', '.timing.jsonl', '.artifacts']):
            parser.error('refusing to overwrite evidence: ' + name)
    deadline = time.monotonic() + 900
    failed = False
    for index, workload in plan:
        row = run_sample(ROOT, evidence, args.series, workload, index, args.rounds, tuples,
                         batch_file if tuples else None, deadline)
        failed |= row['exit'] != 0 or not row['inputs_unchanged'] or not row['runtime_unchanged'] or bool(row['capture_errors'])
        if row['interrupted']:
            break
    return int(failed)


if __name__ == '__main__':
    raise SystemExit(main())
