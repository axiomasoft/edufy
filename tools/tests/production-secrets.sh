#!/usr/bin/env bash
# Exercise the host CLI, container mounts and Redis against disposable fixtures.
set -euo pipefail
cd "$(dirname "$0")/../.."

python3 - "${EDUFY_PHP_BINARY:-php}" <<'PY'
import base64
import hashlib
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
from tempfile import TemporaryDirectory
from time import monotonic, sleep
from uuid import uuid4

command = [sys.argv[1], "tools/bin/secrets"]
docker = os.environ.get("EDUFY_DOCKER_BIN") or "docker"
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


def docker_run(*args, env=None, data=None):
    result = subprocess.run([docker, *args], env=env, input=data, capture_output=True, timeout=180)
    assert result.returncode == 0, f"Docker {args[0]} failed (exit {result.returncode})"
    return result.stdout.strip()


def check_mount(root, container, expected, secrets):
    result = subprocess.run([sys.argv[1], "tools/bin/lib/secret-mount-check.php",
                             f"--container={container}", "--service=school", f"--secrets-dir={root}", "--kind=owner"],
                            capture_output=True, timeout=30)
    output = result.stdout + result.stderr
    assert all(secret not in output for secret in secrets), "mount checker leaked a secret"
    if expected is None:
        assert result.returncode == 0, "mount checker rejected a correct directory bind"
    else:
        assert result.returncode == 1 and output.strip() == f"FAIL: school secret mount drift ({expected})".encode(), expected


def rotate_key(key):
    old_inode = key.stat().st_ino
    temporary = key.with_name(".rotated-key")
    temporary.write_bytes(b"base64:" + base64.b64encode(os.urandom(32)) + b"\n")
    temporary.chmod(0o444)
    temporary.replace(key)
    assert key.stat().st_ino != old_inode


def verify_container_mount(root):
    image = os.environ.get("EDUFY_SECRETS_TEST_PHP_IMAGE", "php:8.6-cli-alpine")
    for mode in ("readonly", "writable", "file"):
        container = f"edufy-t21-mount-{uuid4().hex}"
        source = root / "school"
        target = "/run/secrets/school"
        directory = source
        password = directory / "DB_PASSWORD"
        key = directory / "APP_KEY"
        if mode == "file":
            source = key
            target += "/APP_KEY"
        mount = f"type=bind,source={source},target={target}"
        if mode != "writable":
            mount += ",readonly"
        try:
            docker_run("run", "-d", "--name", container, "--network", "none", "--user", "33:33",
                       "--tmpfs", "/run:exec,mode=0755,uid=33,gid=33", "--mount", mount,
                       "--entrypoint", "sh", image, "-ec", "exec sleep 300")
            secrets = [key.read_bytes().strip(), password.read_bytes().strip()]
            if mode == "file":
                inode = int(docker_run("exec", container, "stat", "-c", "%i", target))
                assert inode == key.stat().st_ino
                rotate_key(key)
                secrets.append(key.read_bytes().strip())
                assert int(docker_run("exec", container, "stat", "-c", "%i", target)) == inode
            if mode != "readonly":
                check_mount(root, container, "mount", secrets)
                continue

            docker_run("exec", container, "sh", "-ec", '''
                test "$(id -u)" = 33
                for file in APP_KEY DB_PASSWORD wire.json; do
                    cat "/run/secrets/school/$file" >/dev/null
                done
                test "$(ls /run/secrets)" = school
                test ! -e /run/secrets/student && test ! -e /run/secrets/release
            ''')
            check_mount(root, container, None, secrets)

            rotate_key(key)
            secrets.append(key.read_bytes().strip())
            inode = docker_run("exec", container, "stat", "-c", "%i", target + "/APP_KEY")
            assert int(inode) == key.stat().st_ino
            check_mount(root, container, None, secrets)

            # Replacing the directory itself leaves Docker pinned to the previous directory inode.
            stale = root / ".stale-school"
            directory.rename(stale)
            directory.mkdir(mode=0o755)
            try:
                for file in stale.iterdir():
                    replacement = directory / file.name
                    replacement.write_bytes(file.read_bytes())
                    replacement.chmod(0o444)
                check_mount(root, container, "APP_KEY", secrets)
            finally:
                for replacement in directory.iterdir():
                    replacement.unlink()
                directory.rmdir()
                stale.rename(directory)
        finally:
            subprocess.run([docker, "rm", "-f", container], capture_output=True, timeout=30)
    print("production-secrets: uid 33 isolation, atomic rotation and file/RW/inode drift rejection verified")


def verify_redis_restart(root, manifests):
    env = dict(environment, EDUFY_SECRETS_DIR=str(root), DB_DATABASE="edufy_probe", DB_USERNAME="probe",
               REDIS_MAXMEMORY="512mb", COMPOSE_PROFILES="")
    for service in manifests:
        env[f"EDUFY_{service.upper()}_IMAGE"] = f"example.invalid/edufy/{service}@sha256:" + "1" * 64
    for image in ("FILES_EXCHANGE", "VAULTER_COLLAB_HUB", "VAULTER_SHEETS_RUNTIME", "VAULTER_SHEETS_REALTIME"):
        env[f"EDUFY_{image}_IMAGE"] = f"example.invalid/edufy/{image.lower()}@sha256:" + "1" * 64
    render = subprocess.run([sys.argv[1], "tools/bin/compose-prod", "--render", "--files"], capture_output=True, check=True)
    model = json.loads(docker_run("compose", "--env-file", "/dev/null", "-f", "-", "config", "--format", "json",
                                  env=env, data=render.stdout))
    redis = model["services"]["redis"]
    container = f"edufy-t21-redis-{uuid4().hex}"
    volume = container + "-data"

    def wait_healthy():
        deadline = monotonic() + 45
        while monotonic() < deadline:
            state = docker_run("inspect", "--format", "{{.State.Health.Status}}", container)
            if state == b"healthy":
                return
            sleep(1)
        raise AssertionError("Redis healthcheck timed out")

    try:
        docker_run("volume", "create", volume)
        docker_run("run", "-d", "--name", container, "--network", "none", "--health-cmd", "redis-cli ping",
                   "--health-interval", "1s", "--mount", f"type=volume,source={volume},target=/data",
                   redis["image"], *redis["command"])
        wait_healthy()
        assert docker_run("exec", container, "redis-cli", "SET", "student_redis_test_session", "session-fixture") == b"OK"
        docker_run("restart", container)
        wait_healthy()
        assert docker_run("exec", container, "redis-cli", "GET", "student_redis_test_session") == b"session-fixture"
        for key, value in [("appendonly", b"yes"), ("appendfsync", b"everysec"), ("maxmemory-policy", b"noeviction")]:
            assert docker_run("exec", container, "redis-cli", "CONFIG", "GET", key) == key.encode() + b"\n" + value
        docker_run("exec", container, "test", "-s", "/data/appendonlydir/appendonly.aof.manifest")
    finally:
        subprocess.run([docker, "rm", "-f", container], capture_output=True, timeout=30)
        subprocess.run([docker, "volume", "rm", volume], capture_output=True, timeout=30)
    print("production-secrets: Redis session survived restart with multi-part AOF and noeviction")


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
    services = []
    for manifest in Path("apps").glob("*/service.json"):
        service = json.loads(manifest.read_text())
        service_id, schema = service["id"], service["db"]["schema"]
        services.append(service_id)
        expected[f"{service_id}/APP_KEY"] = expected[f"{service_id}/wire.json"] = 0o444
        if schema is not None:
            expected[f"{service_id}/DB_PASSWORD"] = 0o444
            expected[f"release/{schema}_migrator"] = expected[f"release/{schema}_maintenance"] = 0o600
    paths = sorted(root.rglob("*"))
    files = [p for p in paths if p.is_file()]
    assert {str(p.relative_to(root)) for p in files} == set(expected)
    assert "release/public_portal_maintenance" in expected and "release/public_portal_migrator" in expected
    assert "public/DB_PASSWORD" in expected and "release/public_runtime" not in expected
    assert all(stat.S_IMODE(p.stat().st_mode) == (0o700 if p in (root, root / "release") else 0o755)
               for p in [root] + paths if p.is_dir())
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

    # Re-run init on a pre-T21 runtime directory. It updates only the directory mode.
    password.parent.chmod(0o700)
    run("check", root, success=False)
    run("init", root)
    assert stat.S_IMODE(password.parent.stat().st_mode) == 0o755
    assert snapshot(files) == before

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
                                   (password.parent, 0o777, 0o755),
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
    daemon = subprocess.run([docker, "info", "--format", "{{.ServerVersion}}"], capture_output=True, timeout=30)
    if daemon.returncode != 0:
        sys.exit("production-secrets: Docker daemon unavailable; live mount and Redis checks did not run")
    verify_container_mount(root)
    verify_redis_restart(root, services)
PY
