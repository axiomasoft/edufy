#!/usr/bin/env python3
"""Reserve one disposable suite network; never adopt or prune existing resources."""

import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile


DEFAULT_POOL = "10.244.0.0/16"
TOKEN_LABEL = "net.edufy.suite-network-token"
PRIVATE_POOLS = tuple(map(ipaddress.ip_network, ("10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16")))


class NetworkError(Exception):
    pass


class CommandError(NetworkError):
    pass


def command(argv):
    try:
        result = subprocess.run(argv, capture_output=True, text=True, timeout=30)
    except (OSError, subprocess.TimeoutExpired) as error:
        raise NetworkError(f"{argv[0]} unavailable or timed out: {error}") from error
    if result.returncode:
        raise CommandError(f"{' '.join(argv[:3])}: {result.stderr.strip() or result.stdout.strip()}")
    return result.stdout.strip()


def json_command(argv):
    try:
        value = json.loads(command(argv))
    except ValueError as error:
        raise NetworkError(f"{argv[0]} returned invalid JSON") from error
    if not isinstance(value, list) or any(not isinstance(row, dict) for row in value):
        raise NetworkError(f"{argv[0]} returned an invalid inventory")
    return value


def prefix(value):
    try:
        return ipaddress.ip_network(value, strict=False)
    except (ValueError, TypeError) as error:
        raise NetworkError(f"invalid inventory subnet: {value!r}") from error


def route_prefixes(own_bridge=None):
    routes = json_command(["ip", "-j", "-4", "route", "show", "table", "all"])
    # Some VPNs express a default route as two complementary /1 routes. Treat
    # only a matched pair with the same forwarding attributes like /0; a lone
    # half or a pair on different interfaces/tables remains an occupied route.
    split = {}
    for route in routes:
        if route.get("dst") in ("0.0.0.0/1", "128.0.0.0/1") and isinstance(route.get("dev"), str):
            key = tuple(route.get(field) for field in ("dev", "table", "metric", "gateway", "protocol", "type"))
            split.setdefault(key, set()).add(route["dst"])
    defaults = {key for key, halves in split.items() if halves == {"0.0.0.0/1", "128.0.0.0/1"}}
    result = []
    for route in routes:
        if route.get("dev") == own_bridge and own_bridge is not None:
            continue
        destination = route.get("dst")
        if destination == "default":
            continue
        key = tuple(route.get(field) for field in ("dev", "table", "metric", "gateway", "protocol", "type"))
        if destination in ("0.0.0.0/1", "128.0.0.0/1") and key in defaults:
            continue
        network = prefix(destination)
        if network.version != 4:
            raise NetworkError("IPv6 prefix in IPv4 host route inventory")
        if network.prefixlen:
            result.append(network)
    return result


def occupied_prefixes():
    ids = command(["docker", "network", "ls", "--quiet"]).split()
    if any(not re.fullmatch(r"[a-f0-9]{12,64}", identity) for identity in ids):
        raise NetworkError("invalid Docker network IDs")
    networks = json_command(["docker", "network", "inspect", *ids]) if ids else []
    if len(networks) != len(ids):
        raise NetworkError("incomplete Docker network inventory")
    result = route_prefixes()
    for network in networks:
        ipam = network.get("IPAM")
        if not isinstance(ipam, dict):
            raise NetworkError("missing Docker IPAM inventory")
        configs = ipam.get("Config") or []
        if not isinstance(configs, list) or any(not isinstance(row, dict) for row in configs):
            raise NetworkError("invalid Docker IPAM inventory")
        for config in configs:
            if "Subnet" not in config:
                raise NetworkError("missing Docker IPAM subnet")
            network = prefix(config["Subnet"])
            if network.version == 4:
                result.append(network)
    return result


def pool_from(value):
    try:
        pool = ipaddress.ip_network(value, strict=True)
    except ValueError as error:
        raise NetworkError("suite network pool must be a canonical RFC1918 IPv4 CIDR") from error
    if pool.version != 4 or not 16 <= pool.prefixlen <= 24 or not any(pool.subnet_of(p) for p in PRIVATE_POOLS):
        raise NetworkError("suite network pool must be an RFC1918 IPv4 /16 through /24")
    return pool


def choose_subnet(pool, occupied):
    for candidate in pool.subnets(new_prefix=24):
        if not any(candidate.overlaps(existing) for existing in occupied):
            return candidate
    raise NetworkError(f"no free suite /24 in {pool}; configure EDUFY_SUITE_NETWORK_POOL")


def save(path, receipt):
    with tempfile.NamedTemporaryFile(mode="w", dir=path.parent, prefix=".network-", delete=False) as stream:
        temporary = Path(stream.name)
        json.dump(receipt, stream, indent=2)
        stream.write("\n")
    try:
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def load(path, run, token):
    if path.is_symlink():
        raise NetworkError("network receipt must not be a symlink")
    try:
        receipt = json.loads(path.read_text())
    except (OSError, ValueError) as error:
        raise NetworkError(f"cannot read network receipt: {error}") from error
    if not isinstance(receipt, dict):
        raise NetworkError("invalid network receipt")
    if (receipt.get("version") != 1 or receipt.get("run_id") != run
            or not re.fullmatch(r"s[0-9]+", run) or not re.fullmatch(r"[a-f0-9]{32}", token)
            or receipt.get("token") != token
            or receipt.get("name") != f"edufy-suite-{run}-{token[:12]}"):
        raise NetworkError("network receipt ownership does not match this run")
    if receipt.get("id") is not None and not re.fullmatch(r"[a-f0-9]{64}", str(receipt["id"])):
        raise NetworkError("invalid network ID in receipt")
    return receipt


def owned_network(receipt):
    identity = receipt.get("id") or receipt["name"]
    try:
        networks = json_command(["docker", "network", "inspect", identity])
    except CommandError as error:
        if "no such network" in str(error).lower() or re.search(r"network .+ not found", str(error).lower()):
            return None
        raise
    if len(networks) != 1:
        raise NetworkError("ambiguous suite network identity")
    network = networks[0]
    labels = network.get("Labels") or {}
    ipam = network.get("IPAM")
    configs = ipam.get("Config") if isinstance(ipam, dict) else None
    valid_subnet = (isinstance(configs, list) and len(configs) == 1 and isinstance(configs[0], dict)
                    and receipt.get("subnet") is not None and configs[0].get("Subnet") == receipt["subnet"])
    if (network.get("Name") != receipt["name"] or network.get("Driver") != "bridge"
            or not isinstance(labels, dict) or not valid_subnet
            or labels.get(TOKEN_LABEL) != receipt["token"]
            or labels.get("net.edufy.test-run") != receipt["run_id"]
            or labels.get("net.edufy.purpose") != "workspace-tools"
            or not re.fullmatch(r"[a-f0-9]{64}", str(network.get("Id", "")))
            or (receipt.get("id") is not None and network["Id"] != receipt["id"])):
        raise NetworkError("refusing to adopt or remove a network without exact run ownership")
    return network


def reserve(path, run, token, pool):
    if not re.fullmatch(r"s[0-9]+", run) or not re.fullmatch(r"[a-f0-9]{32}", token):
        raise NetworkError("invalid suite run ID or network token")
    # Persist the identity before any Docker mutation, including a lost create reply.
    receipt = {"version": 1, "run_id": run, "token": token,
               "name": f"edufy-suite-{run}-{token[:12]}", "pool": str(pool),
               "subnet": None, "id": None, "status": "allocating"}
    with path.open("x") as stream:
        json.dump(receipt, stream, indent=2)
        stream.write("\n")
    rejected = []
    for attempt in range(8):
        occupied = occupied_prefixes() + rejected
        subnet = choose_subnet(pool, occupied)
        receipt.update(subnet=str(subnet), excluded_prefixes=sorted(set(map(str, occupied))))
        save(path, receipt)
        try:
            identity = command(["docker", "network", "create", "--driver", "bridge", "--subnet", str(subnet),
                                "--label", "net.edufy.purpose=workspace-tools",
                                "--label", f"net.edufy.test-run={run}", "--label", f"{TOKEN_LABEL}={token}", receipt["name"]])
        except NetworkError as error:
            # A daemon may have committed the create even when the CLI lost its reply.
            network = owned_network(receipt)
            if network is None:
                if isinstance(error, CommandError) and "pool overlaps with other one" in str(error).lower():
                    rejected.append(subnet)
                    continue
                raise
            identity = network["Id"]
        if not re.fullmatch(r"[a-f0-9]{64}", identity):
            raise NetworkError("Docker did not return a full network ID; receipt retained for cleanup")
        receipt.update(id=identity, status="reserved")
        save(path, receipt)
        network = owned_network(receipt)
        if network is None:
            raise NetworkError("new suite network disappeared")
        options = network.get("Options") or {}
        if not isinstance(options, dict):
            raise NetworkError("invalid bridge options in Docker inventory")
        bridge = options.get("com.docker.network.bridge.name") or "br-" + identity[:12]
        if any(subnet.overlaps(route) for route in route_prefixes(bridge)):
            raise NetworkError("host route changed during suite network allocation")
        return identity
    raise NetworkError("suite network allocation lost eight races; no run admitted")


def release(path, run, token):
    if not path.exists() and not path.is_symlink():
        return
    receipt = load(path, run, token)
    network = owned_network(receipt)
    if network is not None:
        # Docker refuses removal while endpoints remain. Never force or prune.
        command(["docker", "network", "remove", network["Id"]])
    receipt["status"] = "released"
    save(path, receipt)


def main():
    try:
        if len(sys.argv) != 5 or sys.argv[1] not in {"reserve", "release"}:
            raise NetworkError("usage: suite-network.py reserve|release RECEIPT RUN_ID TOKEN")
        action, path, run, token = sys.argv[1], Path(sys.argv[2]), sys.argv[3], sys.argv[4]
        if action == "reserve":
            print(reserve(path, run, token, pool_from(os.environ.get("EDUFY_SUITE_NETWORK_POOL", DEFAULT_POOL))))
        else:
            release(path, run, token)
        return 0
    except (NetworkError, OSError) as error:
        print(f"suite network: {error}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
