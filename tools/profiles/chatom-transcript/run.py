#!/usr/bin/env python3
"""Install/test the current Chatom + PLAN2 candidate in the actual community app through bind overlays.

No checkout, worktree, production activation or changes to the app's normal lock/vendor.
Host assertions are always dispatched through tools/bin/test. This profile does not certify R1–R12.
"""
from __future__ import annotations

import argparse
import fcntl
import ipaddress
import json
import os
from pathlib import Path
import secrets
import hashlib
import shutil
import subprocess
import time

ROOT = Path(__file__).resolve().parents[3]
HERE = Path(__file__).resolve().parent


def parse_arguments() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("prepare", "install", "test"))
    parser.add_argument("--chatom", type=Path, required=True)
    parser.add_argument("--agentools", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--image", default="edufy/tools:local")
    parser.add_argument("--postgres", default="postgres:17")
    parser.add_argument("--subnet", default="10.253.242.0/28")
    parser.add_argument("--filter", default="TranscriptCandidateProfileTest")
    parser.add_argument("--suite", choices=("unit", "application", "integration"), default="integration")
    parser.add_argument("--module", choices=("Messenger", "Files"), default="Messenger")
    return parser.parse_args()


def run_profile(args: argparse.Namespace) -> int:
    output = args.output.resolve()
    chatom, agentools = args.chatom.resolve(strict=True), args.agentools.resolve(strict=True)
    if output == ROOT or output == ROOT / "apps/community" or any(output == p for p in (chatom, agentools)):
        raise ValueError("A separate evidence directory is required")
    output.mkdir(parents=True, exist_ok=True)
    vendor = output / "vendor"
    vendor.mkdir(exist_ok=True)
    if vendor.is_symlink():
        raise ValueError("The profile vendor must be a regular isolated directory")
    moderation_profile = output / 'moderation'
    moderation_profile.mkdir(exist_ok=True)
    moderation_vendor = moderation_profile / 'vendor'
    moderation_vendor.mkdir(exist_ok=True)
    if moderation_vendor.is_symlink():
        raise ValueError('The owner profile vendor must be a regular isolated directory')
    files_profile = output / 'files'
    files_profile.mkdir(exist_ok=True)
    files_vendor = files_profile / 'vendor'
    files_vendor.mkdir(exist_ok=True)
    if files_vendor.is_symlink():
        raise ValueError('The Files profile vendor must be a regular isolated directory')
    ai_profile = output / 'ai'
    ai_profile.mkdir(exist_ok=True)
    ai_vendor = ai_profile / 'vendor'
    ai_vendor.mkdir(exist_ok=True)
    if ai_vendor.is_symlink():
        raise ValueError('The AI profile vendor must be a regular isolated directory')
    commerce_profile = output / 'commerce'
    commerce_profile.mkdir(exist_ok=True)
    commerce_vendor = commerce_profile / 'vendor'
    commerce_vendor.mkdir(exist_ok=True)
    if commerce_vendor.is_symlink():
        raise ValueError('The Commerce profile vendor must be a regular isolated directory')
    platform_profile = output / 'platform'
    platform_profile.mkdir(exist_ok=True)
    platform_vendor = platform_profile / 'vendor'
    platform_vendor.mkdir(exist_ok=True)
    if platform_vendor.is_symlink():
        raise ValueError('The Platform profile vendor must be a regular isolated directory')
    content_profile = output / 'content'
    content_profile.mkdir(exist_ok=True)
    content_vendor = content_profile / 'vendor'
    content_vendor.mkdir(exist_ok=True)
    if content_vendor.is_symlink():
        raise ValueError('The Content profile vendor must be a regular isolated directory')
    if args.action != 'prepare':
        for directory in (output, moderation_profile, files_profile, ai_profile, commerce_profile, platform_profile, content_profile):
            for name in ('composer.json', 'composer.lock'):
                file = directory / name
                if not file.is_file() or file.is_symlink():
                    raise ValueError('Prepare a fresh profile with the current runner before install/test: ' + str(file))
    commands: list[list[str]] = []

    def run(argv: list[str], *, check: bool = True, capture: bool = False) -> subprocess.CompletedProcess:
        commands.append(argv)
        (output / ("commands-" + args.action + "-" + token + ".json")).write_text(json.dumps(commands, indent=2) + "\n")
        return subprocess.run(argv, check=check, text=True, capture_output=capture)

    mounts = ["-v", f"{ROOT}:/app", "-v", f"{chatom}:/app/.private/chatom:ro",
              "-v", f"{agentools}:/app/.private/agentools:ro",
              "-v", f"{output / 'composer.json'}:/app/apps/community/composer.json",
              "-v", f"{output / 'composer.lock'}:/app/apps/community/composer.lock",
              "-v", f"{vendor}:/app/apps/community/vendor",
              '-v', f'{moderation_profile / "composer.json"}:/app/apps/moderation/composer.json',
              '-v', f'{moderation_profile / "composer.lock"}:/app/apps/moderation/composer.lock',
              '-v', f'{moderation_vendor}:/app/apps/moderation/vendor',
              '-v', f'{files_profile / "composer.json"}:/app/apps/files/composer.json',
              '-v', f'{files_profile / "composer.lock"}:/app/apps/files/composer.lock',
              '-v', f'{files_vendor}:/app/apps/files/vendor',
              '-v', f'{ai_profile / "composer.json"}:/app/apps/ai/composer.json',
              '-v', f'{ai_profile / "composer.lock"}:/app/apps/ai/composer.lock',
              '-v', f'{ai_vendor}:/app/apps/ai/vendor',
              '-v', f'{commerce_profile / "composer.json"}:/app/apps/commerce/composer.json',
              '-v', f'{commerce_profile / "composer.lock"}:/app/apps/commerce/composer.lock',
              '-v', f'{commerce_vendor}:/app/apps/commerce/vendor',
              '-v', f'{platform_profile / "composer.json"}:/app/apps/platform/composer.json',
              '-v', f'{platform_profile / "composer.lock"}:/app/apps/platform/composer.lock',
              '-v', f'{platform_vendor}:/app/apps/platform/vendor',
              '-v', f'{content_profile / "composer.json"}:/app/apps/content/composer.json',
              '-v', f'{content_profile / "composer.lock"}:/app/apps/content/composer.lock',
              '-v', f'{content_vendor}:/app/apps/content/vendor']
    token = secrets.token_hex(6)
    # Project files stay ordinary. Assemble only the changed namespace and migration
    # directories in this invocation's owned output, then shadow those existing
    # directories in Docker. No checkout or whole-module/project copy is created.
    overlays = json.loads((HERE / 'overlays/manifest.json').read_text())
    for entry in overlays:
        source = ROOT / entry['target']
        actual = hashlib.sha256(source.read_bytes()).hexdigest() if source.is_file() else None
        if actual != entry['base_sha256']:
            raise ValueError('Candidate base changed; reconcile before applying overlay: ' + entry['target'])
        if hashlib.sha256((HERE / entry['overlay']).read_bytes()).hexdigest() != entry['candidate_sha256']:
            raise ValueError('Candidate digest changed; refresh the reviewed manifest: ' + entry['overlay'])
    shadow = output / 'inputs' / token
    # Mount the test fixture directory as a unit so Docker cannot create a file
    # mountpoint in the concurrently developed ordinary module.
    tests = shadow / 'tests'
    shutil.copytree(ROOT / 'modules/community/Messenger/tests', tests)
    (tests / 'Integration').mkdir(exist_ok=True)
    for file in (HERE / 'tests').iterdir():
        shutil.copyfile(file, tests / 'Integration' / file.name)
    for file in (HERE / 'overlays/tests/Fixtures').glob('*'):
        (tests / 'Fixtures').mkdir(exist_ok=True)
        shutil.copyfile(file, tests / 'Fixtures' / file.name)
    shutil.copyfile(HERE / 'owner-boundaries.json', tests / 'owner-boundaries.json')
    mounts.extend(['-v', f'{tests}:/app/modules/community/Messenger/tests:ro'])
    for relative in ('src/Infrastructure/Chatom', 'database/migrations', 'src/Infrastructure/Persistence',
                     'src/Infrastructure/Clients/Moderation', 'src/Domain/Models', 'src/Application/Holding', 'src/Application/Gate'):
        source = ROOT / 'modules/community/Messenger' / relative
        target = shadow / relative
        target.mkdir(parents=True)
        for file in source.iterdir():
            if file.is_symlink() or not file.is_file():
                raise ValueError('Expected regular owner source files')
            shutil.copyfile(file, target / file.name)
        candidate = HERE / 'overlays' / relative
        if candidate.is_dir():
            for file in candidate.iterdir():
                shutil.copyfile(file, target / file.name)
        mounts.extend(['-v', f'{target}:/app/modules/community/Messenger/{relative}:ro'])
    identity_fixtures = shadow / 'identity-fixtures'
    shutil.copytree(ROOT / 'modules/identity/Identity/tests/Fixtures', identity_fixtures)
    for file in (HERE / 'overlays/identity/tests/Fixtures').iterdir():
        shutil.copyfile(file, identity_fixtures / file.name)
    mounts.extend(['-v', f'{identity_fixtures}:/app/modules/identity/Identity/tests/Fixtures:ro'])
    school_fixtures = shadow / 'school-fixtures'
    shutil.copytree(ROOT / 'modules/school/Contingent/tests/Fixtures', school_fixtures)
    for file in (HERE / 'overlays/school/tests/Fixtures').iterdir():
        shutil.copyfile(file, school_fixtures / file.name)
    mounts.extend(['-v', f'{school_fixtures}:/app/modules/school/Contingent/tests/Fixtures:ro'])
    content_fixtures = shadow / 'content-fixtures'
    shutil.copytree(ROOT / 'modules/content/ContentStudio/tests/Fixtures', content_fixtures)
    mounts.extend(['-v', f'{content_fixtures}:/app/modules/content/ContentStudio/tests/Fixtures:ro'])
    moderation_fixtures = shadow / 'moderation-fixtures'
    shutil.copytree(ROOT / 'modules/moderation/Moderation/tests/Fixtures', moderation_fixtures)
    for file in (HERE / 'overlays/moderation/tests/Fixtures').iterdir():
        shutil.copyfile(file, moderation_fixtures / file.name)
    mounts.extend(['-v', f'{moderation_fixtures}:/app/modules/moderation/Moderation/tests/Fixtures:ro'])
    moderation_providers = shadow / 'moderation-providers.php'
    shutil.copyfile(HERE / 'overlays/moderation/bootstrap/providers.php', moderation_providers)
    mounts.extend(['-v', f'{moderation_providers}:/app/apps/moderation/bootstrap/providers.php:ro'])
    for relative, target in [
        ('overlays/community/service.json', '/app/apps/community/service.json'),
        ('overlays/moderation/contracts/provider-unconfigured.schema.json',
         '/app/contracts/moderation/events/moderation.provider.unconfigured/v1.schema.json'),
        ('overlays/moderation/resources/events-registry.json',
         '/app/modules/moderation/Moderation/resources/events-registry.json'),
    ]:
        path = shadow / Path(relative).name
        shutil.copyfile(HERE / relative, path)
        mounts.extend(['-v', f'{path}:{target}:ro'])
    (output / ('overlay-inputs-' + token + '.json')).write_text(json.dumps({
        str(p.relative_to(shadow)): hashlib.sha256(p.read_bytes()).hexdigest()
        for p in sorted(shadow.rglob('*')) if p.is_file()}, indent=2) + '\n')
    label = "edufy.chatom-transcript=" + token
    common = ["docker", "run", "--label", label, "--user", f"{os.getuid()}:{os.getgid()}",
              "-e", "APP_ENV=testing", "-e", "COMPOSER_MIRROR_PATH_REPOS=1",
              "-e", "COMPOSER_HOME=/tmp/composer-home",
              "-e", "COMPOSER_CACHE_DIR=/app/storage/hybrid/tools/composer-cache", *mounts]

    if args.action == "prepare":
        if (output / "composer.json").exists() or (output / "composer.lock").exists():
            raise ValueError("Refusing to overwrite an existing profile; use install or a fresh output directory")
        manifest = json.loads((ROOT / "apps/community/composer.json").read_text())
        manifest["require"].update({"axiomasoft/chatom": "dev-main as 1.0.0", "agentools/chatom": "dev-main",
                                    "agentools/platform-postgres": "dev-main", "agentools/platform-chatom": "dev-main", "laravel/framework": "13.35.0",
                                    "opis/json-schema": "2.6.0", "edufy/messenger-transcript": "dev-main"})
        manifest["minimum-stability"] = "dev"
        manifest["repositories"].append({"type": "path", "url": "../../modules/community/Messenger/integrations/transcript",
                                         "options": {"reference": "config", "versions": {"edufy/messenger-transcript": "dev-main"}}})
        for relative, package in (("chatom/integrations/agentools-chatom", "agentools/chatom"),
                                  ("agentools/packages/agentools-core", "agentools/platform-core"),
                                  ("agentools/packages/agentools-postgres", "agentools/platform-postgres"),
                                  ("agentools/packages/agentools-chatom", "agentools/platform-chatom"),
                                  ("agentools/php", "agentools/sdk")):
            manifest["repositories"].append({"type": "path", "url": "../../.private/" + relative,
                                               "options": {"reference": "config", "versions": {package: "dev-main"}}})
        for repository in manifest["repositories"]:
            repository.setdefault("options", {})["symlink"] = False
        (output / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
        (output / "composer.lock").write_bytes((ROOT / "apps/community/composer.lock").read_bytes())
        for name in ('composer.json', 'composer.lock'):
            (moderation_profile / name).write_bytes((ROOT / 'apps/moderation' / name).read_bytes())
            (files_profile / name).write_bytes((ROOT / 'apps/files' / name).read_bytes())
            (ai_profile / name).write_bytes((ROOT / 'apps/ai' / name).read_bytes())
            (platform_profile / name).write_bytes((ROOT / 'apps/platform' / name).read_bytes())
            (commerce_profile / name).write_bytes((ROOT / 'apps/commerce' / name).read_bytes())
            (content_profile / name).write_bytes((ROOT / 'apps/content' / name).read_bytes())
        return 0

    try:
        if args.action == "install":
            run([*common, '--network', 'bridge', '-w', '/app/apps/content', '--entrypoint', 'composer', args.image,
                 'install', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-w', '/app/apps/content', '--entrypoint', 'composer', args.image,
                 'reinstall', 'edufy/content-studio', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-e', 'COMPOSER_MIRROR_PATH_REPOS=1',
                 '-w', '/app/apps/platform', '--entrypoint', 'composer', args.image,
                 'install', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-w', '/app/apps/platform', '--entrypoint', 'composer', args.image,
                 'reinstall', 'edufy/platform', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-e', 'COMPOSER_MIRROR_PATH_REPOS=1',
                 '-w', '/app/apps/commerce', '--entrypoint', 'composer', args.image,
                 'install', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-e', 'COMPOSER_MIRROR_PATH_REPOS=1',
                 '-w', '/app/apps/ai', '--entrypoint', 'composer', args.image,
                 'install', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-w', '/app/apps/ai', '--entrypoint', 'composer', args.image,
                 'reinstall', 'edufy/ai-core', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-e', 'COMPOSER_MIRROR_PATH_REPOS=1',
                 '-w', '/app/apps/files', '--entrypoint', 'composer', args.image,
                 'install', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, '--network', 'bridge', '-e', 'COMPOSER_MIRROR_PATH_REPOS=1',
                 '-w', '/app/apps/moderation', '--entrypoint', 'composer', args.image,
                 'install', '--no-interaction', '--no-scripts', '--no-progress'])
            run([*common, "--network", "bridge", "-w", "/app/apps/community", "--entrypoint", "composer", args.image,
                 "update", "axiomasoft/chatom", "agentools/*", "edufy/messenger-transcript", "edufy/messenger", "opis/json-schema", "--with-dependencies",
                 "--no-interaction", "--no-scripts", "--no-progress"])
            # Path mirrors use config refs; refresh changed runtime bytes even when the manifest is unchanged.
            run([*common, "--network", "bridge", "-w", "/app/apps/community", "--entrypoint", "composer", args.image,
                 "reinstall", "edufy/messenger", "edufy/messenger-transcript", "agentools/platform-core", "agentools/platform-postgres",
                 "agentools/platform-chatom", "agentools/chatom", "--no-interaction", "--no-scripts", "--no-progress"])
            return 0

        subnet = ipaddress.ip_network(args.subnet, strict=True)
        if not subnet.is_private or subnet.version != 4 or subnet.prefixlen != 28:
            raise ValueError("A dedicated private IPv4 /28 subnet is required")
        network_ids = run(["docker", "network", "ls", "-q"], capture=True).stdout.split()
        networks = json.loads(run(["docker", "network", "inspect", *network_ids], capture=True).stdout) if network_ids else []
        for network in networks:
            for config in network.get("IPAM", {}).get("Config", []) or []:
                if config.get("Subnet"):
                    existing = ipaddress.ip_network(config["Subnet"])
                    if existing.version == subnet.version and subnet.overlaps(existing):
                        raise ValueError("The selected test subnet overlaps an existing network")
        # The real runner requires every discovered file to be accounted for. This overlay adds
        # only the explicit profile case as runnable; it changes no existing dispositions or exemptions.
        ledger = json.loads((ROOT / "architecture/ledger/test-migration.json").read_text())
        ledger["active"]["files"].append({
            "file": "modules/community/Messenger/tests/Integration/TranscriptCandidateProfileTest.php",
            "status": "moved", "runner_results": [], "dependency_scan_exempt": False, "original_sha256": None,
            "note": "Explicit candidate profile: installed tuple/schema and bounded native host checks; external owner fixtures remain, not R1–R12 acceptance.",
        })
        (output / "test-migration.json").write_text(json.dumps(ledger, indent=2) + "\n")
        common.extend(["-v", f"{output / 'test-migration.json'}:/app/architecture/ledger/test-migration.json:ro"])
        # This explicit candidate composition exercises actual local implementations.
        # The ordinary service catalog and external-owner availability stay unchanged.
        capabilities = json.loads((ROOT / "apps/community/bootstrap/catalog/capabilities.json").read_text())
        local_methods = [
            "community.infrastructure.persistence.channelmetastorerepository.create",
            "community.infrastructure.persistence.channelmetastorerepository.findByChatomRef",
            "community.application.gate.messengergate.authorizeConnection",
            "community.application.gate.messengergate.checkScope",
            "community.application.gate.messengergate.hasLegitimateAdultChildRelationship",
            "community.application.gate.messengergate.actorLinkedToStudentClass",
            "community.application.gate.messengergate.actorLinkedToStudentClub",
            "community.application.policies.connectionpolicyresolver.findPolicy",
            "community.application.policies.connectionpolicyresolver.findPlatformPolicy",
            "community.application.policies.agegate.check",
            "community.infrastructure.persistence.moderationrecordstorerepository.hideByModerator",
            "community.infrastructure.persistence.heldmessagestorerepository.createHeldWithReport",
            "community.infrastructure.persistence.heldmessagestorerepository.markReleased",
            "community.application.messengerevents.publish",
        ]
        for method in local_methods:
            entry = capabilities["capabilities"][method]
            if entry["owner"] != "community":
                raise ValueError("Candidate local method must belong to community")
            entry.update(available=True, reason="Explicit isolated Chatom candidate composition; actual local code, external owners remain separate")
        (output / "capabilities.json").write_text(json.dumps(capabilities, indent=2) + "\n")
        common.extend(["-v", f"{output / 'capabilities.json'}:/app/apps/community/bootstrap/catalog/capabilities.json:ro"])
        content_capabilities = json.loads((ROOT / 'apps/content/bootstrap/catalog/capabilities.json').read_text())
        content_methods = [
            'content.application.knowledge.kbresolver.resolve',
            'content.application.knowledge.kbcandidatequery.publishedForTopic',
            'content.application.knowledge.publication.publishentry.execute',
            'content.application.knowledge.publication.submitentry.execute',
            'content.application.knowledge.publication.archiveentry.execute',
            'content.infrastructure.knowledge.legalpublicationgateimpl.isCleared',
            'content.infrastructure.knowledge.kbcacheinvalidator.touchTopic',
            'content.application.knowledge.publication.publicationguards.canPublish',
            'content.application.knowledge.publication.kbentrypublicationactions.preparePublish',
            'content.infrastructure.moderation.kbprescreenadapter.screen',
        ]
        for method in content_methods:
            entry = content_capabilities['capabilities'][method]
            if entry['owner'] != 'content':
                raise ValueError('Candidate Content method must belong to content')
            entry.update(available=True, reason='Explicit isolated human Content transcript composition; actual local implementation')
        content_catalog = output / 'content-capabilities.json'
        content_catalog.write_text(json.dumps(content_capabilities, indent=2) + "\n")
        common.extend(['-v', f'{content_catalog}:/app/apps/content/bootstrap/catalog/capabilities.json:ro'])
        network, database = "edufy-chatom-" + token, "edufy-chatom-pg-" + token
        run(["docker", "network", "create", "--label", label, "--subnet", str(subnet), network])
        try:
            run(["docker", "run", "-d", "--name", database, "--label", label, "--network", network,
                 "--network-alias", "pgsql", "-e", "POSTGRES_USER=edufy_baseline",
                 "-e", "POSTGRES_PASSWORD=disposable-profile-only", "-e", "POSTGRES_DB=postgres",
                 "--tmpfs", "/var/lib/postgresql/data", args.postgres])
            for _ in range(150):
                if subprocess.run(["docker", "exec", database, "pg_isready", "-U", "edufy_baseline"], capture_output=True).returncode == 0:
                    break
                time.sleep(0.1)
            else:
                raise RuntimeError("The profile PostgreSQL did not become ready")
            run_id = "chatom_" + token
            result = run([*common, "--network", network, "-e", "TEST_RUN_ID=" + run_id, "-e", "DB_HOST=pgsql",
                          "-e", "DB_PORT=5432", "-e", "DB_USERNAME=edufy_baseline", "-e", "DB_PASSWORD=disposable-profile-only",
                          "-w", "/app", "--entrypoint", "php", args.image, "tools/bin/test", "module", args.module,
                          "--suite", args.suite, "--filter=" + args.filter,
                          "--out=/app/storage/hybrid/chatom-transcript-" + token + ".json"], check=False)
            receipt = ROOT / ("storage/hybrid/chatom-transcript-" + token + ".json")
            if receipt.is_file():
                (output / ("host-" + token + ".json")).write_bytes(receipt.read_bytes())
            return result.returncode
        finally:
            # Only these labelled disposable containers and this newly-created network are eligible.
            run(["docker", "stop", database], check=False, capture=True)
            run(["docker", "container", "prune", "--force", "--filter", "label=" + label], check=False, capture=True)
            run(["docker", "network", "remove", network], check=False, capture=True)
    finally:
        run(["docker", "container", "prune", "--force", "--filter", "label=" + label], check=False, capture=True)


PROFILE_NAMES = ("", "moderation", "files", "ai", "commerce", "platform", "content")
OWNER_FILE = ".chatom-transcript-owner.json"


def payload_paths(output: Path) -> list[Path]:
    return [output / "vendor", *[output / name for name in PROFILE_NAMES if name], output / "inputs"]


def guard_payload_paths(output: Path) -> None:
    for path in payload_paths(output):
        if path.is_symlink() or path.resolve() != path:
            raise ValueError("Refusing a redirected profile payload: " + str(path))


def claim_output(args: argparse.Namespace) -> tuple[Path, dict]:
    output = args.output.resolve()
    repositories = {"edufy": ROOT.resolve(), "chatom": args.chatom.resolve(strict=True),
                    "agentools": args.agentools.resolve(strict=True)}
    for repository in repositories.values():
        if output == repository or output in repository.parents:
            raise ValueError("Refusing canonical repository or its ancestor as profile output")
        if output.is_relative_to(repository) and not any(
            output != base and output.is_relative_to(base)
            for base in (repository / "var/quality", repository / "storage/hybrid")
        ):
            raise ValueError("In-repository profile output must be inside a disposable evidence directory")
    output.mkdir(parents=True, exist_ok=True)
    guard_payload_paths(output)
    owner = {"schema": "edufy.chatom-transcript-output/v1", "output": str(output),
             "runner": str(HERE / "run.py"),
             "repositories": {key: str(value) for key, value in repositories.items()}}
    marker = output / OWNER_FILE
    if marker.is_symlink():
        raise ValueError("Refusing a redirected profile ownership receipt")
    if marker.exists():
        recorded = json.loads(marker.read_text())
        if any(recorded.get(key) != value for key, value in owner.items()) or not isinstance(recorded.get("nonce"), str):
            raise ValueError("Profile output belongs to another runner or repository tuple")
        owner = recorded
    else:
        # Compact receipts from a previous cleaned run may remain. Never adopt arbitrary materialized data.
        for path in payload_paths(output):
            if path.exists() and (not path.is_dir() or any(path.iterdir())):
                raise ValueError("Refusing unowned materialized profile payload: " + str(path))
        owner["nonce"] = secrets.token_hex(16)
        marker.write_text(json.dumps(owner, indent=2) + "\n")
    return output, owner


def restore_profile_manifests(output: Path) -> None:
    for name in PROFILE_NAMES:
        if not name:
            continue
        for filename in ("composer.json", "composer.lock"):
            saved = output / ("profile-" + name + "-" + filename)
            target = output / name / filename
            if saved.is_file() and not saved.is_symlink() and not target.exists():
                target.parent.mkdir(exist_ok=True)
                target.write_bytes(saved.read_bytes())


def finish_profile(output: Path, owner: dict, phases: list[dict], error: str | None) -> None:
    marker = output / OWNER_FILE
    if marker.is_symlink() or json.loads(marker.read_text()) != owner:
        raise ValueError("Profile ownership changed; refusing payload cleanup")
    guard_payload_paths(output)
    receipt = {"schema": "edufy.chatom-transcript-cleanup/v1", "phases": phases,
               "error": error, "metadata_sha256": {}, "removed": [], "cleanup": "pending"}
    receipt_path = output / ("cleanup-" + secrets.token_hex(6) + ".json")
    try:
        # Capture only compact Composer metadata hashes. Source overlays already have per-run hash receipts.
        for name in PROFILE_NAMES:
            for relative in ("composer.json", "composer.lock", "vendor/composer/installed.json"):
                path = output / name / relative
                if path.is_file() and not path.is_symlink():
                    data = path.read_bytes()
                    receipt["metadata_sha256"][str(path.relative_to(output))] = hashlib.sha256(data).hexdigest()
                    if name and relative in ("composer.json", "composer.lock"):
                        (output / ("profile-" + name + "-" + relative)).write_bytes(data)
        receipt_path.write_text(json.dumps(receipt, indent=2) + "\n")
    finally:
        guard_payload_paths(output)
        for path in payload_paths(output):
            if path.is_dir():
                shutil.rmtree(path)
                receipt["removed"].append(str(path.relative_to(output)))
            elif path.exists():
                path.unlink()
                receipt["removed"].append(str(path.relative_to(output)))
        receipt["cleanup"] = "completed"
        receipt_path.write_text(json.dumps(receipt, indent=2) + "\n")


def main() -> int:
    args = parse_arguments()
    output, owner = claim_output(args)
    lock_path = output / ".chatom-transcript.lock"
    if lock_path.is_symlink():
        raise ValueError("Refusing a redirected profile lock")
    with lock_path.open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        phases: list[dict] = []
        error = None

        def invoke(action: str) -> int:
            phase = {"action": action, "exit": None}
            phases.append(phase)
            result = run_profile(argparse.Namespace(**{**vars(args), "action": action}))
            phase["exit"] = result
            return result

        try:
            if args.action != "prepare":
                restore_profile_manifests(output)
            if args.action == "test":
                manifests = [output / name / file for name in PROFILE_NAMES for file in ("composer.json", "composer.lock")]
                if not all(path.is_file() and not path.is_symlink() for path in manifests):
                    result = invoke("prepare")
                    if result != 0:
                        return result
                if not all((output / name / "vendor/autoload.php").is_file() for name in PROFILE_NAMES):
                    result = invoke("install")
                    if result != 0:
                        return result
            return invoke(args.action)
        except BaseException as failure:
            error = type(failure).__name__
            raise
        finally:
            finish_profile(output, owner, phases, error)


if __name__ == "__main__":
    raise SystemExit(main())
