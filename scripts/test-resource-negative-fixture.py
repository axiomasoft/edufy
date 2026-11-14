#!/usr/bin/env python3
"""Prove that a cached config in a separate fixture fails before app boot."""

import os
import shutil
import subprocess
from pathlib import Path
from tempfile import TemporaryDirectory


root = Path(__file__).resolve().parents[1]
source = root / "tests/Support/TestResourceGuard.php"
# Adapter require_once's this chassis path from its own directory.
chassis = root / "packages/testing/src/TestResourceGuard.php"
with TemporaryDirectory(prefix="edufy-p2-cache-fixture-") as directory:
    fixture = Path(directory)
    guard = fixture / "tests/Support/TestResourceGuard.php"
    guard.parent.mkdir(parents=True)
    shutil.copyfile(source, guard)
    chassis_copy = fixture / "packages/testing/src/TestResourceGuard.php"
    chassis_copy.parent.mkdir(parents=True)
    shutil.copyfile(chassis, chassis_copy)
    cache = fixture / "bootstrap/cache/config.php"
    cache.parent.mkdir(parents=True)
    cache.write_text("<?php return [];\n")
    environment = os.environ.copy()
    environment["TEST_RUN_ID"] = "p2_cache_fixture"
    result = subprocess.run(
        ["php", "-r", f"require {str(guard)!r}; Tests\\Support\\TestResourceGuard::configure();"],
        env=environment,
        capture_output=True,
        text=True,
        check=False,
    )
    output = result.stdout + result.stderr
    if result.returncode == 0 or "bootstrap/cache/config.php" not in output:
        raise SystemExit("config-cache negative fixture did not fail closed")
    print(f"CONFIG_CACHE_REJECTED child_exit={result.returncode}")
