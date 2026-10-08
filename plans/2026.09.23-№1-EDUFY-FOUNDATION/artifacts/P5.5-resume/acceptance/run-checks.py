"""Sequential, owned-resource acceptance. No discovery/admission mutations."""
from pathlib import Path
from datetime import datetime, timezone
import hashlib
import json
import os
import shutil
import subprocess
import time

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[4]
RESOURCE = 'p5_close_a'


def run(name, argv, module=None):
    started = datetime.now(timezone.utc).isoformat()
    before = time.monotonic()
    print('RUN ' + name, flush=True)
    with (HERE / (name + '.log')).open('w') as output:
        child = subprocess.run(argv, cwd=ROOT, env={**os.environ, 'TEST_RUN_ID': RESOURCE},
                               stdout=output, stderr=subprocess.STDOUT)
    (HERE / (name + '.exit')).write_text(str(child.returncode) + '\n')
    record = {'name': name, 'command': argv, 'TEST_RUN_ID': RESOURCE,
              'start': started, 'end': datetime.now(timezone.utc).isoformat(),
              'duration_seconds': round(time.monotonic() - before, 3), 'exit': child.returncode,
              'log': name + '.log', 'log_sha256': hashlib.sha256((HERE / (name + '.log')).read_bytes()).hexdigest()}
    with (HERE / 'commands.jsonl').open('a') as output:
        output.write(json.dumps(record, ensure_ascii=False) + '\n')
    if module:
        source = ROOT / 'storage/framework/testing/runs' / RESOURCE / 'module-runner' / (module.lower() + '-consumers')
        target = HERE / ('module-' + module)
        assert not target.exists(), 'Do not overwrite saved module evidence.'
        shutil.copytree(source, target)
        shutil.copyfile(HERE / 'final-source-manifest.json', target / 'revision.json')
    print('EXIT ' + name + ' ' + str(child.returncode), flush=True)
    print('\n'.join((HERE / (name + '.log')).read_text().splitlines()[-8:]), flush=True)
    if child.returncode:
        raise SystemExit(child.returncode)


if __name__ == '__main__':
    for name, file, method in [
        ('counts-final', 'Government/ContingentSnapshotCountsTest.php', 'test_counts_students'),
        ('historical-counts-final', 'Government/ContingentSnapshotCountsTest.php', 'test_historical_grade_counts'),
        ('enrollment-post-static', 'Notifications/EnrollmentAcceptanceTest.php', 'test_fsm01_ac1'),
        ('expulsion-post-static', 'Notifications/EnrollmentAcceptanceTest.php', 'test_fsm04_ac1'),
    ]:
        run(name, ['make', 'test', 'ARGS=tests/Feature/' + file + ' --filter=' + method + ' --colors=never'])
    for name, file in [('government-counts-reverse', 'Government/ContingentSnapshotCountsTest.php'),
                       ('notifications-post-static-reverse', 'Notifications/EnrollmentAcceptanceTest.php')]:
        run(name, ['make', 'test', 'ARGS=tests/Feature/' + file + ' --order-by=reverse --colors=never'])
    for module in ['Analytics', 'Government', 'Files', 'Notifications']:
        run(module + '-final', ['make', 'test-module', 'MODULE=' + module, 'INCLUDE_CONSUMERS=1'], module=module)
