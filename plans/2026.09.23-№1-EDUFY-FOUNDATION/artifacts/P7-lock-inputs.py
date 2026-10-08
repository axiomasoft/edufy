#!/usr/bin/env python3
"""Digest-bound Composer package identities; installation/audit still use the full lock."""
import argparse
import hashlib
import json
from pathlib import Path


def render(repo):
    raw = (repo / "composer.lock").read_bytes()
    lock = json.loads(raw)
    rows = []
    for scope in ("packages", "packages-dev"):
        for package in lock.get(scope, []):
            rows.append([scope, package["name"], package["version"],
                         package.get("source"), package.get("dist")])
    result = {"schema": "edufy-composer-lock-inputs/v1", "source": "composer.lock",
              "source_sha256": hashlib.sha256(raw).hexdigest(),
              "content_hash": lock.get("content-hash"),
              "columns": ["scope", "name", "version", "source", "dist"],
              "packages": rows, "package_count": len(rows),
              "platform": lock.get("platform"), "platform_dev": lock.get("platform-dev"),
              "aliases": lock.get("aliases"), "stability_flags": lock.get("stability-flags"),
              "minimum_stability": lock.get("minimum-stability"),
              "prefer_stable": lock.get("prefer-stable"), "prefer_lowest": lock.get("prefer-lowest"),
              "plugin_api_version": lock.get("plugin-api-version"),
              "limit": "All package identities/source/dist revisions retained. Other package metadata is bound by the full lock digest; Composer installation and security audit must consume the original complete lock, not this summary."}
    return json.dumps(result, ensure_ascii=False, separators=(",", ":")) + "\n"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true")
    args = parser.parse_args()
    plan = Path(__file__).resolve().parents[1]
    expected = render(plan.parent.parent)
    target = plan / "artifacts/P7-lock-inputs.json"
    if args.check:
        if not target.is_file() or target.read_text() != expected:
            parser.exit(1, "lock input summary stale; regenerate before bundle capture\n")
    else:
        target.write_text(expected)


if __name__ == "__main__":
    main()
