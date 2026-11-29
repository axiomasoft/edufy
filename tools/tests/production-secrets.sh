#!/usr/bin/env bash
# Exercise the host CLI against disposable directories. Never print file contents.
set -euo pipefail
cd "$(dirname "$0")/../.."

python3 - "${EDUFY_PHP_BINARY:-php}" <<'PY'
import hashlib
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
from tempfile import TemporaryDirectory

command = [sys.argv[1], "tools/bin/secrets"]
environment = {key: value for key, value in os.environ.items() if key != "EDUFY_SECRETS_DIR"}


def run(action, root=None, success=True):
    env = environment.copy()
    if root is not None:
        env["EDUFY_SECRETS_DIR"] = str(root)
    result = subprocess.run(command + [action], env=env, capture_output=True)
    if (result.returncode == 0) != success:
        raise AssertionError(f"unexpected exit {result.returncode} for {action} on {root}")
    return result.stdout + result.stderr


def snapshot(paths):
    return {p: (p.stat().st_ino, hashlib.sha256(p.read_bytes()).digest()) for p in paths}


def check_failure_without_writing(root):
    for action in ("check", "init"):
        run(action, root, success=False)


with TemporaryDirectory(prefix="edufy-host-secrets-") as work:
    temporary = Path(work).resolve()
    root = temporary / "private"
    for action in ("check", "init"):
        run(action, success=False)
        run(action, "relative-path", success=False)
    run("check", root, success=False)
    assert not root.exists()

    # Independent PHP processes must publish complete files without replacing an earlier winner.
    env = dict(environment, EDUFY_SECRETS_DIR=str(root))
    workers = [subprocess.Popen(command + ["init"], env=env, stdout=subprocess.PIPE,
                                stderr=subprocess.PIPE) for _ in range(8)]
    for worker in workers:
        worker.communicate(timeout=30)
        assert worker.returncode == 0, "one concurrent initializer failed"

    expected = {"pgsql/POSTGRES_PASSWORD": 0o444}
    for manifest in Path("apps").glob("*/service.json"):
        service = json.loads(manifest.read_text())
        service_id, schema = service["id"], service["db"]["schema"]
        expected[f"{service_id}/APP_KEY"] = expected[f"{service_id}/wire.json"] = 0o444
        if schema is not None:
            expected[f"{service_id}/DB_PASSWORD"] = 0o444
            expected[f"release/{schema}_migrator"] = expected[f"release/{schema}_maintenance"] = 0o600
    paths = sorted(root.rglob("*"))
    files = [p for p in paths if p.is_file()]
    assert {str(p.relative_to(root)) for p in files} == set(expected)
    assert "release/public_portal_maintenance" in expected and "release/public_portal_migrator" in expected
    assert "public/DB_PASSWORD" in expected and "release/public_runtime" not in expected
    assert all(stat.S_IMODE(p.stat().st_mode) == 0o700 for p in [root] + paths if p.is_dir())
    assert all(stat.S_IMODE(p.stat().st_mode) == expected[str(p.relative_to(root))] for p in files)
    generated = [p for p in files if p.name != "wire.json"]
    assert len({p.read_bytes() for p in generated}) == len(generated), "generated credentials must be independent"

    # init is also used with an operator-supplied password and an existing wire configuration.
    password = root / "public/DB_PASSWORD"
    wire = root / "student/wire.json"
    for p, value in [(password, "existing-test-password"), (wire, '{"STUDENT_IDENTITY_SERVICE_CREDENTIAL":"non-production-fixture-for-preservation"}')]:
        p.chmod(0o600)
        p.write_text(value + "\n")
        p.chmod(0o444)
    before = snapshot(files)
    for action in ("init", "check"):
        output = run(action, root)
        assert password.read_bytes().strip() not in output
        assert wire.read_bytes().strip() not in output
    assert snapshot(files) == before, "check or repeated init changed a pre-existing credential"

    link = temporary / "link"
    link.symlink_to(root, target_is_directory=True)
    check_failure_without_writing(link)
    check_failure_without_writing(link / "nested")
    assert not (root / "nested").exists(), "init followed a symlink before rejecting the path"
    outside = temporary / "outside"
    outside.mkdir(mode=0o700)
    external = outside / "original"
    external.write_text("unchanged\n")
    external.chmod(0o600)
    password.unlink()
    password.symlink_to(external)
    check_failure_without_writing(root)
    assert external.read_text() == "unchanged\n" and password.is_symlink()
    password.unlink()
    password.symlink_to(outside / "missing")
    check_failure_without_writing(root)
    assert not (outside / "missing").exists()
    password.unlink()
    password.parent.rename(temporary / "public-backup")
    password.parent.symlink_to(outside, target_is_directory=True)
    check_failure_without_writing(root)
    assert set(outside.iterdir()) == {external}
    password.parent.unlink()
    (temporary / "public-backup").rename(password.parent)
    run("check", root, success=False)
    assert not password.exists()
    run("init", root)
    assert password.is_file()

    release = root / "release/public_portal_migrator"
    for path, unsafe, original in [(root, 0o755, 0o700), (root / "release", 0o750, 0o700),
                                   (release, 0o644, 0o600), (password, 0o466, 0o444), (password, 0o600, 0o444)]:
        path.chmod(unsafe)
        check_failure_without_writing(root)
        path.chmod(original)
    for path, invalid in [(password, b""), (password, b"line1\nline2"), (password, b"x\0y"),
                          (wire, b"[]"), (wire, b'{"PATH":"wrong"}'),
                          (wire, b'{"STUDENT_IDENTITY_SERVICE_CREDENTIAL":"short"}'), (root / "student/APP_KEY", b"base64:AAAA")]:
        saved = path.read_bytes()
        path.chmod(0o600)
        path.write_bytes(invalid)
        path.chmod(0o444)
        check_failure_without_writing(root)
        assert path.read_bytes() == invalid, "init changed invalid existing data"
        path.chmod(0o600)
        path.write_bytes(saved)
        path.chmod(0o444)
    run("check", root)
    print(f"production-secrets: passed layout, permissions, input validation, symlinks, replay and concurrent init ({len(files)} files)")
PY
