#!/usr/bin/env python3
"""Validate the A1 canonical catalog and generate its Markdown view (no app boot).

The three architecture/manifests files are the editable authority. The plan is
boundary-selection evidence, never a runtime fallback or a generator input.
This command proves catalog consistency, not A2 composition or business readiness.
"""

import argparse
import copy
import hashlib
import json
import re
import sys
from pathlib import Path


MANIFEST_DIR = Path("architecture/manifests")
MAP_PATH = Path("docs/03_Dev/design/19_MODULE_MAP.md")
FENCE = re.compile(r"(```json\s*\n)(\{.*?\})(\s*\n```)", re.S)
ROLES = {"http", "worker", "scheduler", "console", "realtime"}
MODULE_KEYS = ("depends_on", "owns_prefixes", "owns_tables", "not_owned", "packages")


class CatalogError(ValueError):
    pass


def require(condition, message):
    if not condition:
        raise CatalogError(message)


def read_json(path):
    def unique_keys(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, f"{path}: duplicate JSON key {key}")
            result[key] = value
        return result

    return json.loads(path.read_text(), object_pairs_hook=unique_keys)


def sha256(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def local_path(root, value, *, directory=False):
    require(isinstance(value, str) and value, "nonempty relative path required")
    relative = Path(value)
    require(not relative.is_absolute() and ".." not in relative.parts,
            f"path must remain inside the project: {value}")
    path = root / relative
    # Refuse escaping symlinks before reading any package source.
    require(path.resolve().is_relative_to(root), f"path escapes project: {value}")
    require(path.is_dir() if directory else path.is_file(), f"missing path: {value}")
    return path


def tree_sha256(path):
    digest = hashlib.sha256()
    for source in sorted(path.rglob("*")):
        if ".git" in source.relative_to(path).parts:
            continue
        require(not source.is_symlink(), f"package copy contains symlink: {source}")
        if source.is_file():
            digest.update(source.relative_to(path).as_posix().encode() + b"\0")
            digest.update(source.read_bytes() + b"\0")
    return digest.hexdigest()


def strings(value, label):
    require(isinstance(value, list), f"{label}: list required")
    require(all(isinstance(item, str) and item for item in value),
            f"{label}: nonempty strings required")
    require(len(value) == len(set(value)), f"{label}: duplicate values")
    return value


def indexed(document, key, identity):
    require(type(document.get("schema_version")) is int and document["schema_version"] == 1,
            f"{key}: unsupported schema_version")
    require(type(document.get("catalog_version")) is int and document["catalog_version"] == 1,
            f"{key}: unsupported catalog_version")
    require(isinstance(document.get(key), list), f"{key}: named array required")
    result = {}
    for entry in document[key]:
        require(isinstance(entry, dict), f"{key}: object entry required")
        name = entry.get(identity)
        require(isinstance(name, str) and name, f"{key}: {identity} required")
        require(name not in result, f"{key}: duplicate {identity} {name}")
        result[name] = entry
    return result


def documents(root):
    return {name: read_json(root / MANIFEST_DIR / f"{name}.json")
            for name in ("modules", "profiles", "packages")}


def rendered_view(document):
    # Keep each module on one line, matching the reviewable historical view.
    header = {key: value for key, value in document.items() if key != "modules"}
    prefix = json.dumps(header, ensure_ascii=False, indent=2)[:-2]
    rows = ",\n".join("    " + json.dumps(module, ensure_ascii=False)
                      for module in document["modules"])
    return prefix + ',\n  "modules": [\n' + rows + "\n  ]\n}"


def generated_markdown(markdown, document):
    match = FENCE.search(markdown)
    require(match is not None, "module map: fenced JSON view missing")
    return markdown[:match.start(2)] + rendered_view(document) + markdown[match.end(2):]


def validate(root, docs, *, check_view=True, evidence_cache=None):
    cache = {} if evidence_cache is None else evidence_cache

    def cached(key, load):
        if key not in cache:
            cache[key] = load()
        return cache[key]

    modules = indexed(docs["modules"], "modules", "name")
    profiles = indexed(docs["profiles"], "profiles", "id")
    packages = indexed(docs["packages"], "packages", "id")
    require(len(modules) == 21, "catalog must contain exactly 21 modules")
    require(len(profiles) == 15, "catalog must contain exactly 15 profiles")
    require("core" not in profiles, "core runtime is forbidden")
    require(docs["profiles"].get("module_count") == 21 and
            docs["profiles"].get("profile_count") == 15 and
            docs["profiles"].get("runtime_process_pair_count") == 56,
            "declared catalog counts drifted")
    require(docs["profiles"].get("composition_status") == "A1_catalog_only_A2_bootstrap_pending",
            "A1 does not prove runtime composition")
    require(docs["packages"].get("activation_status") == "inventory_not_bootstrap_allowlist",
            "package inventory must not claim bootstrap activation")
    require(docs["modules"].get("table_access_mode") == "explicit" and
            docs["modules"].get("table_ownership_manifest") == "data-ownership.json",
            "production table access requires exact data-ownership authority")

    owner_by_module, schemas, pairs = {}, set(), set()
    for name, profile in profiles.items():
        require(re.fullmatch(r"[a-z][a-z0-9_]*", name), f"invalid profile id: {name}")
        members = strings(profile.get("modules"), f"{name}.modules")
        roles = strings(profile.get("process_roles"), f"{name}.process_roles")
        require(roles and set(roles) <= ROLES, f"{name}: unknown or empty process roles")
        require("realtime" not in roles or name == "community", "realtime belongs to community")
        pairs.update((name, role) for role in roles)
        for module in members:
            require(module in modules, f"{name}: unknown module {module}")
            require(module not in owner_by_module, f"duplicate service owner for {module}")
            owner_by_module[module] = name
        schema = profile.get("schema")
        if name == "admin":
            require(profile.get("kind") == "bff" and members == [] and schema is None,
                    "admin must be a BFF without business modules/schema")
        else:
            require(profile.get("kind") == "owner" and members, f"{name}: owner modules required")
            require(isinstance(schema, str) and re.fullmatch(r"[a-z][a-z0-9_]*", schema),
                    f"{name}: invalid schema")
            require(schema not in schemas and schema != "public", f"duplicate/reserved schema: {schema}")
            schemas.add(schema)
        for flag in ("composition_ready", "behavior_ready", "release_ready"):
            require(profile.get(flag) is False, f"{name}: A1 cannot claim {flag}")
        for status in ("structure_status", "release_status"):
            require(profile.get(status) == "planned", f"{name}: A1 cannot advance {status}")
        expected_behavior = "not_implemented_skeleton" if name == "learning" else "planned"
        require(profile.get("behavior_status") == expected_behavior, f"{name}: behavior status drift")
        skeletons = strings(profile.get("skeleton_modules"), f"{name}.skeleton_modules")
        require(set(skeletons) == set(members) & {"Library", "Tutoring"}, f"{name}: skeleton drift")
    require(set(owner_by_module) == set(modules), "every module must have exactly one service owner")
    require(len(pairs) == 56, "catalog must contain exactly 56 runtime/process pairs")
    require(profiles.get("public", {}).get("schema") == "public_portal", "public schema must be public_portal")
    require(docs["profiles"].get("business_sql_capabilities") == [
        {"id": "K1", "owner": "identity", "purpose": "canonical_reference_merge_serialization"},
        {"id": "K2", "owner": "files", "purpose": "commit_time_clean_attachment_binding"}],
        "only Identity K1 and Files K2 are declared business SQL exceptions")
    require(docs["profiles"].get("technical_sql_transport_owner") == "platform",
            "technical transport stewardship must be explicit")

    data = cached("data_ownership", lambda: read_json(local_path(root, str(MANIFEST_DIR / "data-ownership.json"))))
    require(type(data.get("schema_version")) is int and data["schema_version"] == 1 and
            isinstance(data.get("objects"), list), "unsupported data ownership schema")
    exact_tables = {}
    for item in data["objects"]:
        require(isinstance(item, dict) and isinstance(item.get("kind"), str), "invalid data ownership object")
        if item["kind"] != "table":
            continue
        name, owner = item.get("name"), item.get("owner_module")
        require(isinstance(name, str) and name, "exact table name required")
        require(name not in exact_tables, f"duplicate exact table ownership: {name}")
        require(owner in modules, f"{name}: unknown exact table owner")
        require(item.get("owner_service") == owner_by_module[owner], f"{name}: exact owner service drift")
        exact_tables[name] = owner
    require(exact_tables, "exact table ownership cannot be empty")

    shorts, table_owners, prefix_owners, labels = set(), {}, {}, set()
    composer = cached("composer", lambda: read_json(root / "composer.json"))
    positions = {name: index for index, name in enumerate(modules)}
    actual_modules = {p.name for p in (root / "Modules").iterdir() if p.is_dir()}
    require(actual_modules == set(modules), "Modules directory inventory drift")
    for name, module in modules.items():
        short = module.get("module_short")
        require(isinstance(short, str) and re.fullmatch(r"[a-z][a-z0-9]{1,11}", short),
                f"{name}: invalid module_short")
        require(short not in shorts, f"duplicate module_short: {short}")
        shorts.add(short)
        require(module.get("namespace") == name + "\\", f"{name}: namespace drift")
        require(module.get("path") == f"Modules/{name}/src/", f"{name}: module path drift")
        local_path(root, module["path"], directory=True)
        require(composer["autoload"]["psr-4"].get(module["namespace"]) == module["path"],
                f"{name}: Composer PSR-4 drift")
        local_path(root, module.get("passport"))
        provider = module.get("provider", {})
        require(provider.get("class") == name + "\\" + name + "ServiceProvider", f"{name}: provider drift")
        require(provider.get("path") == module["path"] + name + "ServiceProvider.php", f"{name}: provider path drift")
        local_path(root, provider["path"])
        for key in MODULE_KEYS:
            strings(module.get(key), f"{name}.{key}")
        for dependency in module["depends_on"]:
            require(dependency in modules, f"{name}: unknown dependency {dependency}")
            require(positions[dependency] < positions[name], f"{name}: dependency order/cycle {dependency}")
        for key, owners in (("owns_tables", table_owners), ("owns_prefixes", prefix_owners)):
            for item in module[key]:
                require(item not in owners, f"duplicate {key} owner: {item}")
                owners[item] = name
        require(not set(module["owns_tables"]) & set(module["not_owned"]), f"{name}: conflicting table ownership")
        owner = profiles[owner_by_module[name]]
        require(module.get("service") == owner["id"] and module.get("schema") == owner["schema"] and
                module.get("process_roles") == owner["process_roles"], f"{name}: profile mapping drift")
        require(module.get("skeleton") is (name in {"Library", "Tutoring"}), f"{name}: skeleton state drift")
        labels.update(module["packages"])
    for prefix, owner in prefix_owners.items():
        require(all(not other.startswith(prefix) or other_owner == owner
                    for other, other_owner in prefix_owners.items()), f"overlapping prefix ownership: {prefix}")

    # The plan remains a frozen decision input. No runtime loader reads it.
    for document in (docs["modules"], docs["profiles"]):
        evidence = document.get("boundary_input", {})
        path = local_path(root, evidence.get("path"))
        require(evidence.get("purpose") == "boundary_selection_input_only_not_runtime_registry",
                "plan provenance purpose required")
        require(sha256(path) == evidence.get("sha256"), "boundary input digest drift")
        plan = cached("plan", lambda: read_json(path))
        require(plan.get("schema_version") == 1 and plan.get("revision") == evidence.get("revision"),
                "boundary input version drift")
        for profile in plan["profiles"]:
            require(profile["id"] in profiles, f"plan profile missing: {profile['id']}")
            for key in ("modules", "schema", "process_roles", "foundation_slice", "behavior_slice"):
                require(profiles[profile["id"]].get(key) == profile[key], f"plan boundary drift: {profile['id']}.{key}")

    lock = cached("lock", lambda: read_json(root / "composer.lock"))
    installed = cached("installed", lambda: {
        package["name"]: package for package in read_json(root / "vendor/composer/installed.json")["packages"]})
    require(sha256(root / "composer.lock") == docs["packages"].get("lock_sha256"), "composer.lock digest drift")
    require(sha256(root / "vendor/composer/installed.json") == docs["packages"].get("installed_metadata_sha256"),
            "installed package metadata digest drift")
    locked = {p["name"]: (group, p) for group in ("packages", "packages-dev") for p in lock[group]}
    require({p["composer_name"] for p in packages.values() if p.get("availability") == "installed"} == set(locked),
            "locked package inventory drift")
    require(set(installed) == set(locked), "installed/locked package set mismatch")
    for name, package in packages.items():
        consumers = strings(package.get("consumer_profiles"), f"{name}.consumer_profiles")
        require(set(consumers) <= set(profiles), f"{name}: unknown consumer owner")
        strings(package.get("providers"), f"{name}.providers")
        aliases = package.get("aliases")
        require(isinstance(aliases, dict) and all(isinstance(k, str) and isinstance(v, str) and k and v
                                                for k, v in aliases.items()), f"{name}: invalid aliases")
        ownership = package.get("state_ownership", {})
        mode = ownership.get("mode")
        require(mode in {"no_product_state", "product_grant_owner", "single_product_owner"}, f"{name}: unknown ownership mode")
        if mode == "single_product_owner":
            service = ownership.get("service")
            require(service in profiles and service != "admin", f"{name}: unknown product owner")
            owners = strings(ownership.get("modules"), f"{name}.owner_modules")
            require(owners and all(owner_by_module.get(m) == service for m in owners), f"{name}: wrong module owner")
        if "technical_steward" in ownership:
            require(ownership["technical_steward"] == "platform", f"{name}: unknown technical steward")
        provenance = package.get("provenance", {})
        require(provenance.get("external_path_read") is False, f"{name}: external path access forbidden")
        if package.get("availability") == "absent":
            require(package.get("composer_name") not in installed and package.get("composer_name") not in locked,
                    f"{name}: missing dependency is now available; reconcile catalog")
            require(package.get("version") is None and provenance.get("installed_path") is None and
                    package["providers"] == [] and aliases == {} and package.get("provider_files") == [] and
                    package.get("provider_activation") == "unavailable", f"{name}: absent package cannot expose providers")
            continue
        require(package.get("availability") == "installed" and name in locked and package.get("composer_name") == name,
                f"{name}: invalid installed package identity")
        group, actual = locked[name]
        require(package.get("lock_group") == group, f"{name}: lock group drift")
        require(package.get("version") == actual["version"] == installed[name]["version"], f"{name}: package version drift")
        for key in ("dist", "source"):
            require(provenance.get(key) == actual.get(key) == installed[name].get(key), f"{name}: {key} provenance drift")
        declared = actual.get("extra", {}).get("laravel", {})
        require(package["providers"] == declared.get("providers", []) and aliases == (declared.get("aliases") or {}),
                f"{name}: providers/aliases drift from lock")
        require(installed[name].get("extra", {}).get("laravel", {}) == declared, f"{name}: installed provider metadata drift")
        require(provenance.get("installed_path") == "vendor/" + name, f"{name}: installed path drift")
        path = local_path(root, provenance["installed_path"], directory=True)
        require(sha256(local_path(root, str(path.relative_to(root) / "composer.json"))) == provenance.get("installed_composer_sha256"),
                f"{name}: installed Composer file drift")
        if actual.get("dist", {}).get("type") == "path":
            require(not path.is_symlink(), f"{name}: installed path package must be a local copy")
            require(cached("tree:" + name, lambda: tree_sha256(path)) == provenance.get("installed_tree_sha256"),
                    f"{name}: installed source digest drift")
        expected_classes = set(package["providers"]) | set(aliases.values())
        files = package.get("provider_files")
        require(isinstance(files, list) and len(files) == len(expected_classes) and
                {f.get("class") for f in files} == expected_classes, f"{name}: incomplete provider/alias paths")
        for source in files:
            require(source.get("path", "").startswith(provenance["installed_path"] + "/"), f"{name}: foreign provider path")
            require(sha256(local_path(root, source.get("path"))) == source.get("sha256"), f"{name}: provider source drift")
        if group == "packages-dev" or name == "laravel/tinker":
            require(consumers == [] and package.get("kind") == "development_tool", f"{name}: development tool in product profiles")

    legacy_labels = docs["packages"].get("legacy_package_labels", {})
    require(set(legacy_labels) == labels, "legacy package label coverage drift")
    for label, references in legacy_labels.items():
        strings(references, f"package label {label}")
        require(references and set(references) <= set(packages), f"{label}: unresolved package reference")
    for name in ("axioma-studio/azguard-core", "axioma-studio/azguard-context"):
        package = packages[name]
        ownership = package["state_ownership"]
        require(ownership.get("mode") == "product_grant_owner" and ownership.get("technical_steward") == "platform",
                f"{name}: grants require explicit product owners and technical steward")
        semantic = ownership.get("semantic_owners", [])
        require(len(semantic) == 3 and {o.get("service") for o in semantic} == {"identity", "school", "government"},
                f"{name}: missing/duplicate grant semantic owners")
        for owner in semantic:
            strings(owner.get("modules"), f"{name}.semantic_owner.modules")
            require(owner["modules"] and all(owner_by_module.get(m) == owner["service"] for m in owner["modules"]),
                    f"{name}: unknown grant module owner")
            require(bool(owner.get("scope")), f"{name}: explicit grant scope required")
        require(package["consumer_profiles"] == ["identity", "school", "government"], f"{name}: unsupported consumer assignment")
    require(packages["axioma-studio/chatom"]["consumer_profiles"] == ["community"] and
            packages["axioma-studio/chatom"]["state_ownership"].get("service") == "community",
            "Chatom belongs to community")
    sockit = packages.get("ecosystem:SocKit", {})
    require(sockit.get("availability") == "absent" and sockit.get("blocking_slices") == ["C5"] and
            sockit.get("consumer_profiles") == ["community"] and bool(sockit.get("blocker")),
            "missing SocKit must block C5")

    if check_view:
        markdown = (root / MAP_PATH).read_text()
        require(markdown == generated_markdown(markdown, docs["modules"]),
                "generated Markdown drift: run python3 scripts/hybrid/catalog.py generate")
    return {"schema_version": 1, "result": "PASS", "scope": "A1_catalog_consistency_only",
            "modules": len(modules), "profiles": len(profiles), "runtime_process_pairs": len(pairs),
            "exact_owned_tables": len(exact_tables),
            "locked_packages": len(locked), "absent_ecosystem_packages": len(packages) - len(locked),
            "skeleton_modules": [name for name, module in modules.items() if module["skeleton"]],
            "blocked_behavior_slices": ["C5"], "bootstrap_or_behavior_readiness_proven": False}


def self_test(root, docs):
    cache = {}
    validate(root, docs, evidence_cache=cache)

    def package(d, name):
        return next(p for p in d["packages"]["packages"] if p["id"] == name)

    cases = [
        ("unsupported schema", lambda d: d["modules"].update(schema_version=2)),
        ("boolean schema", lambda d: d["modules"].update(schema_version=True)),
        ("unsupported catalog", lambda d: d["profiles"].update(catalog_version=2)),
        ("missing module", lambda d: d["modules"]["modules"].pop()),
        ("duplicate module", lambda d: d["modules"]["modules"].append(d["modules"]["modules"][0])),
        ("unknown dependency", lambda d: d["modules"]["modules"][0]["depends_on"].append("Unknown")),
        ("dependency cycle", lambda d: d["modules"]["modules"][0]["depends_on"].append("Identity")),
        ("unknown owner", lambda d: d["modules"]["modules"][0].update(service="unknown")),
        ("prefix production authorization", lambda d: d["modules"].update(table_access_mode="prefix")),
        ("missing source path", lambda d: d["modules"]["modules"][0].update(passport="absent.md")),
        ("escaping source path", lambda d: d["modules"]["modules"][0].update(passport="../outside.md")),
        ("duplicate table owner", lambda d: d["modules"]["modules"][1]["owns_tables"].append("audit_log")),
        ("duplicate prefix owner", lambda d: d["modules"]["modules"][1]["owns_prefixes"].append("set_")),
        ("duplicate short name", lambda d: d["modules"]["modules"][1].update(module_short="platform")),
        ("missing profile", lambda d: d["profiles"]["profiles"].pop()),
        ("unknown profile module", lambda d: d["profiles"]["profiles"][0]["modules"].append("Unknown")),
        ("duplicate service owner", lambda d: d["profiles"]["profiles"][0]["modules"].append("Identity")),
        ("unknown process role", lambda d: d["profiles"]["profiles"][0]["process_roles"].append("relay")),
        ("duplicate process role", lambda d: d["profiles"]["profiles"][0]["process_roles"].append("http")),
        ("false readiness", lambda d: d["profiles"]["profiles"][0].update(behavior_ready=True)),
        ("skeleton fiction", lambda d: d["modules"]["modules"][6].update(skeleton=False)),
        ("lock drift", lambda d: d["packages"].update(lock_sha256="0" * 64)),
        ("package version drift", lambda d: d["packages"]["packages"][0].update(version="invented")),
        ("unknown package owner", lambda d: d["packages"]["packages"][0].update(consumer_profiles=["unknown"])),
        ("package provider drift", lambda d: d["packages"]["packages"][0]["providers"].append("Foreign\\Provider")),
        ("package alias drift", lambda d: d["packages"]["packages"][0]["aliases"].update(Foreign="Foreign\\Facade")),
        ("source provenance drift", lambda d: d["packages"]["packages"][0]["provenance"].update(installed_tree_sha256="0" * 64)),
        ("boundary input drift", lambda d: d["profiles"]["boundary_input"].update(sha256="0" * 64)),
        ("Chatom foreign owner", lambda d: package(d, "axioma-studio/chatom")["state_ownership"].update(service="identity")),
        ("AzGuard blanket Identity owner", lambda d: package(d, "axioma-studio/azguard-core")["state_ownership"].update(semantic_owners=[{"service": "identity", "modules": ["Identity"], "scope": "everything"}])),
        ("AzGuard invented owner", lambda d: package(d, "axioma-studio/azguard-core")["state_ownership"]["semantic_owners"][0].update(modules=["Unknown"])),
        ("missing SocKit blocker", lambda d: package(d, "ecosystem:SocKit").update(blocking_slices=[])),
        ("admin business schema", lambda d: d["profiles"]["profiles"][-1].update(schema="admin")),
    ]
    passed = []
    for label, mutate in cases:
        candidate = copy.deepcopy(docs)
        mutate(candidate)
        try:
            validate(root, candidate, check_view=False, evidence_cache=cache)
        except CatalogError:
            passed.append(label)
        else:
            raise CatalogError(f"negative check failed to reject: {label}")
    markdown = (root / MAP_PATH).read_text()
    rendered = generated_markdown(markdown, docs["modules"])
    require(generated_markdown(rendered, docs["modules"]) == rendered, "generator is not idempotent")
    require(json.loads(FENCE.search(rendered)[2]) == docs["modules"], "generated view loses metadata")
    drifted = markdown.replace('"schema_version": 1', '"schema_version": 2', 1)
    require(drifted != generated_markdown(drifted, docs["modules"]), "Markdown drift not detected")
    return {"result": "PASS", "negative_checks": len(passed), "rejected": passed,
            "generator_idempotent": True, "generated_view_roundtrip": True,
            "markdown_drift_detected": True, "application_booted": False, "database_accessed": False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=("validate", "check", "generate", "self-test"))
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[2])
    args = parser.parse_args()
    root = args.root.resolve()
    try:
        docs = documents(root)
        if args.command == "self-test":
            result = self_test(root, docs)
        else:
            result = validate(root, docs, check_view=args.command != "generate")
            if args.command == "generate":
                path = root / MAP_PATH
                before = path.read_text()
                after = generated_markdown(before, docs["modules"])
                if after != before:
                    path.write_text(after)
                result["generated_view_changed"] = before != after
        print(json.dumps(result, ensure_ascii=False, sort_keys=True, indent=2))
        return 0
    except (CatalogError, OSError, ValueError, KeyError, TypeError) as error:
        print(json.dumps({"result": "FAIL", "error": str(error)}, ensure_ascii=False), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
