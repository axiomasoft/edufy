#!/usr/bin/env python3
"""Read retained audit evidence; explicit comparisons fail closed, historical reports stay diagnostic."""
import argparse
import json
import math
from pathlib import Path
import statistics

from measurement import (INPUT_SCHEMA, SCHEMA, digest, exclusive_json, identity_errors, resources,
                         result_errors, stable_result, timing_report, validate_tuples)

ROOT = Path(__file__).resolve().parents[2]
AUDIT = Path(__file__).resolve().parent


def evidence_path(evidence, name):
    if not isinstance(name, str) or Path(name).name != name:
        raise ValueError('v2 evidence must stay in its sample directory')
    return evidence / name


def read_sample(file, sample, evidence, root):
    sample = dict(sample, evidence_file=file.name)
    errors = []
    captured = sample.get('schema') in {'validation-measurement/v2', SCHEMA}
    current = sample.get('schema') == SCHEMA
    timing = sample.get('timing')
    if captured:
        timing = evidence_path(evidence, timing)
    else:
        # Legacy paths were repository-relative; same-directory copies remain portable.
        timing = evidence / Path(str(timing)).name
        if not timing.exists():
            timing = root / str(sample.get('timing', 'missing'))
    spans = timing_report(timing)
    sample.update({key: value for key, value in spans.items() if key != 'errors'})
    errors.extend(spans['errors'])
    results, batches = [], []
    if captured:
        directory = evidence_path(evidence, sample.get('artifact_directory'))
        records = sample.get('canonical_results')
        if not isinstance(records, list):
            records = []
            errors.append('missing canonical capture manifest')
        for record in sorted(records, key=lambda item: (item.get('suite_order', 0), item.get('tuple_index', 0))):
            try:
                raw = evidence_path(directory, record.get('path')).read_bytes()
                value = json.loads(raw)
                if digest(raw) != record.get('sha256'):
                    errors.append('captured canonical result hash mismatch')
                (batches if record.get('kind') == 'batch' else results).append(value)
            except (OSError, ValueError, TypeError):
                errors.append('missing/invalid captured canonical result')
        if sample.get('capture_errors'):
            errors.append('canonical capture failed')
        before, after = sample.get('inputs_before'), sample.get('inputs_after')
        if not isinstance(before, dict) or not isinstance(after, dict) or before != after or sample.get('inputs_unchanged') is not True:
            errors.append('sample inputs changed or manifest is missing')
        else:
            if current and before.get('schema') != INPUT_SCHEMA:
                errors.append('unsupported/incomplete input closure manifest')
            for kind in ['harness', 'workload']:
                manifest = before.get(kind, {})
                if not isinstance(manifest.get('files'), dict) or manifest.get('sha256') != digest(json.dumps(manifest.get('files'), sort_keys=True).encode()):
                    errors.append('invalid input manifest: ' + kind)
        if current:
            with_database = any(item.get('suite') != 'unit' for item in sample.get('tuples', []) if isinstance(item, dict))
            errors.extend(identity_errors(sample.get('runtime_before'), with_database))
            errors.extend(identity_errors(sample.get('runtime_after'), with_database))
            if sample.get('runtime_unchanged') is not True or sample.get('runtime_before') != sample.get('runtime_after'):
                errors.append('runtime image/user identity changed during sample')
    else:
        # Existing canonical copies are the historical record; never consult ignored storage.
        candidates = [*evidence.glob(file.stem + '-tuple-*.json'), *evidence.glob(file.stem + '-s*.json')]
        for path in sorted(set(candidates)):
            try:
                results.append(json.loads(path.read_text()))
            except (OSError, ValueError):
                errors.append('invalid legacy canonical copy')
        sample['diagnostic_only'] = True
        errors.append('legacy sample has no reproducible input/capture manifest; diagnostic only')
    if sample.get('exit') != 0 or type(sample.get('exit')) is not int or sample.get('timeout') is not False or sample.get('interrupted', False):
        errors.append('sample failed, timed out or was interrupted')
    if sample.get('error'):
        errors.append('measurement infrastructure failed')
    elapsed = sample.get('elapsed_s')
    if type(elapsed) not in (int, float) or not math.isfinite(elapsed) or not 0 < elapsed <= 120.5:
        errors.append('invalid/excessive external wall')
    if current and sample.get('workload') != 'static':
        try:
            tuples = validate_tuples(sample.get('tuples'))
        except ValueError:
            tuples = []
            errors.append('invalid tuple manifest')
        if len(results) != len(tuples):
            errors.append('canonical tuple count mismatch')
        for index, (result, expected) in enumerate(zip(results, tuples)):
            expected = dict(expected, schema=sample.get('inputs_before', {}).get('services', {}).get(expected['service'], {}).get('schema'))
            errors.extend(f'tuple {index}: {error}' for error in result_errors(result, expected))
            run_ids = spans['run_ids']
            expected_run = (run_ids[0] + '_' + str(index + 1) if len(run_ids) == 1 else None) \
                if sample.get('workload') == 'batch' else (run_ids[index] if index < len(run_ids) else None)
            if result.get('run_id') != expected_run:
                errors.append('canonical run ID does not match timing execution provenance')
        if sample.get('workload') == 'batch':
            if len(batches) != 1 or not isinstance(batches[0], dict) or batches[0].get('status') != 'passed' or batches[0].get('exit') != 0:
                errors.append('missing/failed canonical batch result')
            elif not isinstance(batches[0].get('tuples'), list) or len(batches[0]['tuples']) != len(tuples):
                errors.append('canonical batch tuple count mismatch')
            else:
                for recorded, expected in zip(batches[0]['tuples'], tuples):
                    if recorded.get('status') != 'passed' or recorded.get('raw_exit') != 0 or any(recorded.get(field) != expected.get(field) for field in ['service', 'module', 'suite', 'filter']):
                        errors.append('canonical batch tuple mismatch/failure')
    if captured and not current:
        sample['diagnostic_only'] = True
        errors.append('earlier limited measurement manifest is diagnostic only; repeat with ' + SCHEMA)
    sample['validation_errors'] = sorted(set(errors))
    sample['valid_comparator'] = current and not errors
    sample['canonical_tuple_count'] = len(results)
    return sample, results


def load_samples(evidence, root=ROOT):
    samples, results, load_errors = [], {}, []
    for file in sorted(evidence.glob('*.json')):
        try:
            sample = json.loads(file.read_text())
        except (OSError, ValueError):
            load_errors.append(file.name + ': invalid JSON')
            continue
        if not isinstance(sample, dict) or 'elapsed_s' not in sample:
            continue
        try:
            sample, cases = read_sample(file, sample, evidence, root)
        except (ValueError, TypeError, AttributeError) as error:
            sample = dict(sample, evidence_file=file.name, valid_comparator=False,
                          validation_errors=['invalid evidence shape: ' + type(error).__name__])
            cases = []
        samples.append(sample)
        results[file.name] = cases
    observed = {}
    for sample in samples:
        if sample.get('schema') != SCHEMA:
            continue
        for result in results[sample['evidence_file']]:
            if not isinstance(result, dict):
                continue
            for kind, value in resources(result).items():
                if not isinstance(value, str):
                    continue
                key = (kind, value)
                if key in observed:
                    for affected in [sample, observed[key]]:
                        affected['valid_comparator'] = False
                        affected['validation_errors'].append('reused guarded ' + kind + ' across canonical tuple executions')
                else:
                    observed[key] = sample
    return samples, results, load_errors


def compare(samples, results, left, right):
    errors, pairs = [], []
    selected = []
    for descriptor in [left, right]:
        if ':' not in descriptor:
            return {'left': left, 'right': right, 'valid': False, 'errors': ['comparison requires series:workload']}
        series, workload = descriptor.rsplit(':', 1)
        rows = [row for row in samples if row.get('series', row.get('variant')) == series and row.get('workload') == workload]
        expected = {row.get('expected_samples') for row in rows}
        if len(expected) != 1 or type(next(iter(expected), None)) is not int or not 1 <= next(iter(expected)) <= 3:
            errors.append(descriptor + ': missing/invalid expected sample count')
        elif sorted(row.get('sample_index', -1) for row in rows) != list(range(next(iter(expected)))):
            errors.append(descriptor + ': missing/duplicate samples')
        if any(not row.get('valid_comparator') for row in rows):
            errors.append(descriptor + ': failing/invalid diagnostic sample cannot be compared')
        controls = {row.get('inputs_before', {}).get('harness', {}).get('sha256') for row in rows}
        if len(controls) > 1:
            errors.append(descriptor + ': harness changed within repeat series')
        selected.append(sorted(rows, key=lambda row: row.get('sample_index', -1)))
    if len(selected[0]) != len(selected[1]):
        errors.append('different sample counts')
    for before, after in zip(*selected):
        source_a, source_b = before.get('inputs_before', {}), after.get('inputs_before', {})
        workload_equal = (before.get('tuples') == after.get('tuples')
                          and source_a.get('workload') == source_b.get('workload')
                          and source_a.get('tuple_file_sha256') == source_b.get('tuple_file_sha256'))
        cases_a, cases_b = results[before['evidence_file']], results[after['evidence_file']]
        equal = len(cases_a) == len(cases_b) > 0 and all(stable_result(a) == stable_result(b) for a, b in zip(cases_a, cases_b))
        if not workload_equal:
            errors.append('workload input/selector mismatch')
        if not equal:
            errors.append('canonical tuple outcomes/guarantees differ or are missing')
        if before.get('cache_state') != after.get('cache_state'):
            errors.append('cache-state mismatch')
        if before.get('runtime_before') != after.get('runtime_before'):
            errors.append('runtime tools/PG image or UID/GID mismatch')
        pairs.append({'sample': before.get('sample_index'), 'left': before['evidence_file'], 'right': after['evidence_file'],
                      'left_wall_s': before['elapsed_s'], 'right_wall_s': after['elapsed_s'],
                      'workload_inputs_equal': workload_equal, 'equal_after_run_resource_normalization': equal})
    valid = not errors and bool(pairs)
    report = {'left': left, 'right': right, 'valid': valid, 'errors': sorted(set(errors)), 'samples': pairs}
    if valid:
        for name, rows in zip(['left', 'right'], selected):
            values = [row['elapsed_s'] for row in rows]
            report[name + '_wall_s'] = {'minimum': min(values), 'median': statistics.median(values), 'maximum': max(values)}
        report['median_ratio_right_over_left'] = report['right_wall_s']['median'] / report['left_wall_s']['median']
    return report


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--evidence-dir', type=Path, default=AUDIT / 'evidence')
    parser.add_argument('--compare', nargs=2, action='append', default=[], metavar=('LEFT_SERIES:WORKLOAD', 'RIGHT_SERIES:WORKLOAD'))
    parser.add_argument('--out', type=Path, help='new report file; default stdout, existing evidence is never overwritten')
    args = parser.parse_args(argv)
    samples, results, errors = load_samples(args.evidence_dir.resolve())
    comparisons = [compare(samples, results, *pair) for pair in args.compare]
    report = {'note': 'Inclusive spans overlap. Never sum different span names as total wall. External wall is elapsed_s. '
                      'No explicit --compare means a diagnostic report, not an equivalence verdict.',
              'samples': samples, 'load_errors': errors, 'equivalence': comparisons}
    if args.out:
        exclusive_json(args.out, report)
        print(json.dumps(comparisons, indent=2))
    else:
        print(json.dumps(report, indent=2))
    return int(any(not item['valid'] for item in comparisons))


if __name__ == '__main__':
    raise SystemExit(main())
