#!/usr/bin/env python3
"""Remaining P5.8 checks; requires the owned resource to be preflighted."""
import json, os, pathlib, subprocess, time
artifact = pathlib.Path(__file__).resolve().parent
resource = "p5_archive_resume"
checks = [
    ("arch-resume", ["make", "test", "ARGS=tests/Arch --colors=never --fail-on-skipped"]),
    ("fresh-seed-resume", ["make", "test-artisan", "ARGS=migrate:fresh --seed --force"]),
    ("clean-install-resume", ["make", "test", "ARGS=tests/Feature/Installation/CleanInstallTest.php --colors=never --fail-on-skipped"]),
]
for name, argv in checks:
    start = time.monotonic()
    with (artifact / (name + ".log")).open("w") as log:
        result = subprocess.run(argv, env={**os.environ, "TEST_RUN_ID": resource}, stdout=log, stderr=subprocess.STDOUT)
    record = {"name":name, "argv":argv, "TEST_RUN_ID":resource, "exit":result.returncode, "seconds":round(time.monotonic()-start,3), "log":name+".log"}
    with (artifact / "commands.jsonl").open("a") as stream:
        stream.write(json.dumps(record)+"\n")
    print(json.dumps(record), flush=True)
    if result.returncode:
        raise SystemExit(result.returncode)
