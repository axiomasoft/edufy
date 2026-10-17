#!/usr/bin/env python3
"""Project queue projection into native orch inputs; never launches agents or mutates product/state."""

import argparse
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
PLAN = HERE.parent
ROOT = HERE.parents[2]


def read_json(path):
    return json.loads(path.read_text())


def source_bytes(path):
    """Prefer the unchanged original; use its exact archive only when the original is absent."""
    data = queue()
    expected = data['source_digests'].get(path)
    candidate = ROOT / path
    if candidate.exists() or candidate.is_symlink():
        if not candidate.is_file():
            raise ValueError('frozen source is not a file: ' + path)
    else:
        archive = data.get('source_archives', {}).get(path)
        if archive is not None:
            if expected is None:
                raise ValueError('source archive requires a frozen digest: ' + path)
            candidate = (ROOT / archive).resolve()
            if not candidate.is_relative_to(ROOT.resolve()):
                raise ValueError('source archive is outside the repository: ' + path)
    content = candidate.read_bytes()
    if expected is not None and hashlib.sha256(content).hexdigest() != expected:
        raise ValueError('frozen source changed: ' + path)
    return content


def source_text(source):
    text = source_bytes(source['path']).decode('utf-8')
    selector = source.get('selector')
    if not selector:
        return text
    lines = text.splitlines(keepends=True)
    if selector.startswith('F') and re.fullmatch(r'F\d+', selector):
        start = next(i for i, line in enumerate(lines) if line.startswith('**' + selector + ' —'))
        end = next((i for i in range(start + 1, len(lines)) if re.match(r'^\*\*F\d+ —', lines[i])), len(lines))
    else:
        start = next(i for i, line in enumerate(lines) if line.startswith('## ' + selector + ' —'))
        end = next((i for i in range(start + 1, len(lines)) if lines[i].startswith('## ')), len(lines))
    # Keep the whole original iteration: its common checks/rollback apply to every numbered point.
    return ''.join(lines[start:end])


def queue():
    return read_json(HERE / 'QUEUE.json')


def select(item_id):
    return next(item for item in queue()['items'] if item['id'] == item_id)


def validate():
    data = queue()
    state = read_json(HERE / 'STATE.json')
    ids = [item['id'] for item in data['items']]
    assert len(ids) == len(set(ids)), 'duplicate queue id'
    assert set(ids) == set(state['items']), 'state/queue id mismatch'
    for item_id, result in state['items'].items():
        assert result['status'] in {'pending', 'in_progress', 'done', 'blocked'}, item_id + ': invalid state'
        if result['status'] == 'done':
            assert all(result.get(key) for key in ['run_id', 'head_sha', 'report']), item_id + ': done without evidence'
    for item in data['items']:
        assert set(item['depends_on']) <= set(ids), item['id'] + ': unknown dependency'
        for source in item['sources']:
            assert source_text(source).strip(), item['id'] + ': empty source'
    visiting, visited = set(), set()

    def visit(item_id):
        assert item_id not in visiting, 'dependency cycle at ' + item_id
        if item_id in visited:
            return
        visiting.add(item_id)
        for dependency in select(item_id)['depends_on']:
            visit(dependency)
        visiting.remove(item_id)
        visited.add(item_id)

    for item_id in ids:
        visit(item_id)
    sonnet = [group['id'] for group in data['groups'] if group['reviewer']['provider'] == 'claude-code']
    assert len(sonnet) == 3, 'expected exactly three planned Sonnet review checkpoints'
    for path, expected in data['source_digests'].items():
        assert hashlib.sha256(source_bytes(path)).hexdigest() == expected, 'source changed: ' + path
    expected = set()
    for name in ['03-C.md', '04-D.md']:
        section = None
        for line in (PLAN / 'grok' / name).read_text().splitlines():
            match = re.match(r'^## ([CD]\d+\.\d+) —', line)
            if match:
                section = match.group(1)
            match = re.match(r'^(\d+)\. ', line)
            if section and match:
                expected.add(section + '#' + match.group(1))
    assert expected == set(data['coverage']), 'an original numbered point lost its queue mapping'
    assert all(set(refs) <= set(ids) for refs in data['coverage'].values()), 'unknown coverage item'
    findings = set(data['completed_findings'])
    findings.update(source['selector'] for item in data['items'] for source in item['sources']
                    if re.fullmatch(r'F\d+', source.get('selector', '')))
    assert findings == {f'F{n:02}' for n in range(1, 19)}, 'an audit finding lost its evidence/queue mapping'
    print(json.dumps({'ok': True, 'items': len(ids), 'groups': len(data['groups']), 'sonnet_reviews': sonnet}))


def render():
    state = read_json(HERE / 'STATE.json')
    lines = ['# Execution state', '', 'Generated from STATE.json; coordinator records evidence there.', '',
             '| Group | Item | State | Source |', '|---|---|---|---|']
    for item in queue()['items']:
        status = state['items'][item['id']]['status']
        mark = 'x' if status == 'done' else ' '
        lines.append(f"| {item['group']} | [{mark}] {item['id']} {item['title']} | {status} | {item['source_ref']} |")
    (HERE / 'STATE.md').write_text('\n'.join(lines) + '\n')


def prepare(args):
    item = select(args.item)
    state = read_json(HERE / 'STATE.json')
    if state['items'][args.item]['status'] == 'done' and not args.force:
        raise ValueError('already done: use existing evidence; --force only for an explained changed-input review')
    review = item['kind'] == 'review' and not args.fix
    if args.fix and (item['kind'] != 'review' or not args.findings):
        raise ValueError('a fix requires a review ID and --findings with the confirmed owning correction')
    if args.part and (review or not args.focus or re.fullmatch(r'[a-z0-9][a-z0-9-]*', args.part) is None):
        raise ValueError('a bounded child needs --part <slug> --focus <original sub-scope>; reviews stay grouped')
    group = next(group for group in queue()['groups'] if group['id'] == item['group'])
    execution_root = Path(args.execution_root).resolve() if args.execution_root else ROOT
    if execution_root != ROOT:
        source_git = subprocess.check_output(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'],
                                             cwd=ROOT, text=True).strip()
        target_git = subprocess.check_output(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'],
                                             cwd=execution_root, text=True).strip()
        if source_git != target_git:
            raise ValueError('--execution-root must be a worktree of this repository')
    execution_here = execution_root / HERE.relative_to(ROOT)
    launcher = [sys.executable, '-I', str(execution_root / '.swissknifeman/launcher.py')]
    route = group['reviewer'] if args.fix else queue()['executor']
    if review:
        if not args.base:
            raise ValueError('review requires the captured group --base SHA; never review HEAD..HEAD')
        subprocess.run(['git', 'cat-file', '-e', args.base + '^{commit}'], cwd=execution_root, check=True)
        subprocess.run(['git', 'merge-base', '--is-ancestor', args.base, 'HEAD'], cwd=execution_root, check=True)
        base = subprocess.check_output(['git', 'rev-parse', args.base], cwd=execution_root, text=True).strip()
        head = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=execution_root, text=True).strip()
        if base == head:
            raise ValueError('empty committed review range; use the recorded pre-group base')
    runtime = execution_here / 'runtime'
    runtime.mkdir(exist_ok=True)
    suffix = '-fix' if args.fix else ''
    stem = args.item + ('--' + args.part if args.part else '') + suffix
    excerpt = runtime / (stem + '-source.md')
    excerpt.write_text('\n\n'.join(source_text(source) for source in item['sources']))
    instruction = (
        'Implement only the selected original point; preserve its wording, acceptance criteria and existing verified work. '
        'Split an oversized point into bounded child runs with separate IDs; do not expand its obligations. '
        'Run affected checks from CHECKS.md and retain exact commands, exits and log paths. '
        'Do not repeat a broad green gate. Return a stage-report; coordinator alone records plan state and commits.'
    )
    if item['kind'] == 'reconcile' and not args.fix:
        instruction = ('Reconcile the existing results and verified repairs against every unchanged original acceptance criterion. '
                       'Do not reimplement or rerun already verified unchanged work. Record only concrete remaining gaps as child runs '
                       'under the original point; the original iteration stays open until those are actually resolved. '
                       'Return evidence and exact missing criteria; coordinator records plan status.')
    if review:
        instruction = ('Executor is read-only preparation: confirm Git range and evidence locations, do not perform the audit. '
                       'Report V2 for preparation readiness only; the independent reviewer verdict and every original '
                       'acceptance criterion remain separate and OPEN until proved. '
                       'The separately launched reviewer audits the covered group and integration boundaries, reproduces findings, '
                       'and returns its verdict without product edits. Coordinator preserves review history and caps.')
    elif args.fix:
        instruction = ('Act as executor/fixer on the same selected model as this group reviewer, in a separate call. '
                       'Reproduce and repair only confirmed findings from the named group review; run affected checks. '
                       'Do not change the prior independent verdict. Coordinator owns state and commits.')
    goal = (f"{args.item}: {item['title']}. Original reference: {item['source_ref']}. "
            f"{instruction} Read the exact original source excerpt and this plan's orch/README.md and CHECKS.md. "
            'Preserve module boundaries, authorization, frozen contracts, fixtures and unrelated dirty paths. '
            'Do not write plan/orchestration files, commit, push, merge, deploy or invent a missing external protocol. '
            'Report an actual blocker with evidence and its resumption condition; a missing external product never becomes fake GREEN.')
    if args.part:
        goal += (f' Bounded child {args.item}/{args.part}: {args.focus}. '
                 'For V2, prove every original criterion applicable to this explicit child sub-scope with exact coverage and evidence. '
                 'List only criteria outside this sub-scope separately as parent OPEN, not as child V2 failures; '
                 'never reclassify a genuine in-scope blocker. '
                 'Completing this child never closes the remaining parent acceptance criteria.')
    elif args.focus:
        goal += (f' Execution/review focus: {args.focus}. '
                 'This focus does not replace or reduce the original acceptance criteria.')
    if not review:
        goal += (' Before final reporting, fix authorized internal code/test/setup failures and run affected checks. '
                 'Final status must agree with required check verdicts: if an applicable required V2 still fails, '
                 'return blocked with exact partial coverage, failed criteria and remediation/resumption condition, '
                 'never done or done_with_deviations with V2 fail. Do not mark unproved criteria PASS.')
    verification = ('Preparation readiness only: confirm nonempty immutable range, required sources, evidence locations '
                    'and explicit OPEN blockers for the separate independent reviewer. This does not certify the reviewer '
                    'verdict or original implementation acceptance.' if review else
                    'Prove all applicable original-point acceptance criteria with actual commands, exits and evidence; '
                    'coordinator verifies these before recording done.')
    command = launcher + ['orch', 'input', 'adhoc', '--goal', goal, '--include',
                         'modules/', 'apps/', 'packages/', 'contracts/', 'tools/', 'architecture/', 'docs/',
                         'scripts/', '.ai/', '.github/', 'compose.yaml', 'Makefile',
                         '--exclude', str(PLAN.relative_to(ROOT)), '.composer-opt/', '.private/',
                         '--class', route['model_class'], '--effort', route['effort'],
                         '--check', 'V1=git diff --check',
                         '--procedure', 'V2=' + verification,
                         '--read', 'AGENTS.md', str((HERE / 'README.md').relative_to(ROOT)),
                         str((HERE / 'CHECKS.md').relative_to(ROOT)), str(excerpt.relative_to(execution_root))]
    if args.findings:
        findings = (ROOT / args.findings).resolve()
        if not findings.is_file() or not findings.is_relative_to(ROOT):
            raise ValueError('--findings must be an existing repository-local confirmed finding report')
        command += ['--read', str(findings.relative_to(ROOT))]
    if review:
        # Immutable endpoints make a correction's new candidate a different native input/digest.
        command += ['--review', base + '..' + head]
    result = subprocess.run(command, cwd=execution_root, check=True, capture_output=True, text=True)
    input_file = runtime / (stem + '-input.json')
    input_file.write_text(result.stdout)
    options = execution_here / 'options' / ('review-' + group['reviewer']['provider'] + '.json' if review
                                else 'fix-claude-code.json' if args.fix and route['provider'] == 'claude-code'
                                else 'executor.json')
    config = runtime / (stem + '-runtime.toml')
    content = 'schema_version = 1\n\n[orch.profiles]\ndirs = [' + json.dumps(str(execution_here / 'policies')) + ']\n'
    # Invocation-local, matching the existing host's trusted Docker execution permissions; no machine edit.
    if not review and route['provider'] == 'codex':
        argv = ['codex', '-a', 'never', 'exec', '--json', '--sandbox', 'danger-full-access', '--model', '{model}',
                '-c', 'model_reasoning_effort="{effort}"', '-']
        content += '\n[orch.conductor.argv]\nexecutor = ' + json.dumps(argv) + '\n'
    config.write_text(content)
    launch = launcher + ['orch', '--config', str(config), 'conduct', 'run', '--input', str(input_file),
                         '--options', str(options), '--scenario', 'controlled-audit' if review else 'solo']
    print(json.dumps({'item': args.item, 'input': str(input_file), 'options': str(options),
                      'runtime_config': str(config), 'argv': launch, 'executed': False}, ensure_ascii=False, indent=2))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='verb', required=True)
    for verb in ['check', 'render', 'next']:
        sub.add_parser(verb)
    p = sub.add_parser('prepare')
    p.add_argument('item')
    p.add_argument('--base')
    p.add_argument('--fix', action='store_true')
    p.add_argument('--findings')
    p.add_argument('--part')
    p.add_argument('--focus')
    p.add_argument('--force', action='store_true')
    p.add_argument('--execution-root', help='clean reusable worktree; sources and canonical state stay in this checkout')
    p = sub.add_parser('source')
    p.add_argument('item')
    args = parser.parse_args()
    if args.verb == 'check':
        validate()
    elif args.verb == 'render':
        render()
    elif args.verb == 'prepare':
        prepare(args)
    elif args.verb == 'source':
        print('\n\n'.join(source_text(source) for source in select(args.item)['sources']))
    else:
        state = read_json(HERE / 'STATE.json')
        resume = [key for key, value in state['items'].items() if value['status'] == 'in_progress']
        ready = [item['id'] for item in queue()['items'] if state['items'][item['id']]['status'] == 'pending'
                 and all(state['items'][dep]['status'] == 'done' for dep in item['depends_on'])]
        print(json.dumps({'ready': [] if resume else ready, 'next': None if resume else ready[0] if ready else None,
                          'resume_first': resume,
                          'blocked': [key for key, value in state['items'].items() if value['status'] == 'blocked']}, ensure_ascii=False))


if __name__ == '__main__':
    main()
