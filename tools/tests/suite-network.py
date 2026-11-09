#!/usr/bin/env python3
"""Allocator behavior at the Docker CLI boundary; no live daemon or host routes."""

import importlib.util
import ipaddress
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

SPEC = importlib.util.spec_from_file_location("suite_network", Path(__file__).parents[1] / "bin/lib/suite-network.py")
network = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(network)
TOKEN = "a" * 32
RUN = "s123456789"


class Daemon:
    def __init__(self):
        self.networks = {}
        self.routes = [{"dst": "default"}, {"dst": "0.0.0.0/0"}]
        self.calls = []
        self.mode = None
        self.creates = 0
        self.removes = []

    def execute(self, argv, **options):
        self.calls.append(argv)
        assert options == {"capture_output": True, "text": True, "timeout": 30}
        rc, out, err = 0, "", ""
        if argv[0] == "ip":
            assert argv == ["ip", "-j", "-4", "route", "show", "table", "all"]
            own = [{"dst": n["IPAM"]["Config"][0]["Subnet"], "dev": "br-" + n["Id"][:12]}
                   for n in self.networks.values() if n.get("IPAM", {}).get("Config")]
            out = json.dumps(self.routes + own)
            if self.mode == "invalid-routes":
                out = "not-json"
        elif argv[1:4] == ["network", "ls", "--quiet"]:
            out = "\n".join(self.networks)
        elif argv[1:3] == ["network", "inspect"]:
            rows = [n for identity in argv[3:] for key, n in self.networks.items() if identity in (key, n.get("Name"))]
            if len(rows) != len(argv[3:]):
                rc, err = 1, f"Error response from daemon: network {argv[3]} not found"
            else:
                out = json.dumps(rows)
        elif argv[1:3] == ["network", "create"]:
            self.creates += 1
            subnet = argv[argv.index("--subnet") + 1]
            labels = dict(arg.split("=", 1) for i, arg in enumerate(argv) if i and argv[i - 1] == "--label")
            if self.mode == "permission":
                return subprocess.CompletedProcess(argv, 1, "", "permission denied")
            if self.mode == "race" and self.creates == 1 or self.mode == "always-race":
                return subprocess.CompletedProcess(argv, 1, "", "invalid pool request: Pool overlaps with other one on this address space")
            identity = "b" * 64
            self.networks[identity] = {"Id": identity, "Name": argv[-1], "Driver": "bridge", "Labels": labels,
                                       "Options": {}, "IPAM": {"Config": [{"Subnet": subnet, "Gateway": subnet[:-4] + "1"}]}}
            out = identity
            if self.mode == "lost-reply":
                rc, err = 1, "connection reset by peer"
            if self.mode == "timeout-after-create":
                raise subprocess.TimeoutExpired(argv, 30)
            if self.mode == "interrupt-after-create":
                raise KeyboardInterrupt()
            if self.mode == "bad-id":
                out = "short-id"
            if self.mode == "host-race":
                self.routes.append({"dst": subnet, "dev": "vpn0"})
        elif argv[1:3] == ["network", "remove"]:
            self.removes += argv[3:]
            if self.mode == "active-endpoints":
                return subprocess.CompletedProcess(argv, 1, "", "network has active endpoints")
            del self.networks[argv[3]]
        else:
            raise AssertionError(argv)
        return subprocess.CompletedProcess(argv, rc, out, err)


class AllocatorTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.receipt = Path(self.temp.name) / "network.json"
        self.daemon = Daemon()
        self.patcher = patch.object(network.subprocess, "run", self.daemon.execute)
        self.patcher.start()
        self.addCleanup(self.patcher.stop)

    def reserve(self, token=TOKEN):
        return network.reserve(self.receipt, RUN, token, network.pool_from(network.DEFAULT_POOL))

    def release(self, token=TOKEN):
        return network.release(self.receipt, RUN, token)

    def test_reserves_dedicated_subnet_and_releases_exact_id(self):
        identity = self.reserve()
        receipt = json.loads(self.receipt.read_text())
        self.assertEqual(receipt["subnet"], "10.244.0.0/24")
        self.assertEqual(receipt["status"], "reserved")
        self.release()
        self.assertEqual(self.daemon.removes, [identity])
        self.assertEqual(json.loads(self.receipt.read_text())["status"], "released")
        self.release()  # Already absent is safe, not another deletion.
        self.assertEqual(self.daemon.removes, [identity])

    def test_docker_and_all_host_tables_are_excluded(self):
        self.daemon.networks["f" * 64] = {"Id": "f" * 64, "Name": "foreign", "IPAM": {"Config": [{"Subnet": "10.244.0.0/24"}]}}
        self.daemon.routes += [{"dst": "10.244.1.7/32", "table": "local"}, {"dst": "10.244.2.0/23", "table": 123}]
        self.reserve()
        self.assertEqual(json.loads(self.receipt.read_text())["subnet"], "10.244.4.0/24")
        self.release()
        self.assertEqual(list(self.daemon.networks), ["f" * 64])

    def test_invalid_or_nonprivate_pool_is_refused(self):
        for value in ["127.0.0.0/16", "8.8.0.0/16", "10.244.0.1/16", "10.0.0.0/8", "10.1.0.0/28", "fd00::/16", "garbage"]:
            with self.subTest(value=value), self.assertRaises(network.NetworkError):
                network.pool_from(value)
        self.assertEqual(str(network.pool_from("172.30.0.0/24")), "172.30.0.0/24")

    def test_broad_host_route_exhausts_pool_without_creating(self):
        self.daemon.routes += [{"dst": "10.0.0.0/8", "dev": "vpn0"}]
        with self.assertRaisesRegex(network.NetworkError, "no free"):
            self.reserve()
        self.assertEqual(self.daemon.creates, 0)

    def test_split_default_allows_pool_but_specific_routes_still_exclude(self):
        self.daemon.routes += [{"dst": "0.0.0.0/1", "dev": "vpn0", "metric": 1},
                               {"dst": "128.0.0.0/1", "dev": "vpn0", "metric": 1},
                               {"dst": "10.244.0.0/24", "dev": "vpn0"}]
        self.reserve()
        self.assertEqual(json.loads(self.receipt.read_text())["subnet"], "10.244.1.0/24")
        self.release()

    def test_unmatched_split_route_is_not_a_default(self):
        for second in (None, {"dst": "128.0.0.0/1", "dev": "other"},
                       {"dst": "128.0.0.0/1", "dev": "vpn0", "table": 123}):
            with self.subTest(second=second):
                self.daemon.routes = [{"dst": "0.0.0.0/1", "dev": "vpn0"}] + ([second] if second else [])
                with self.assertRaisesRegex(network.NetworkError, "no free"):
                    self.reserve()
                self.receipt.unlink()
        self.assertEqual(self.daemon.creates, 0)

    def test_invalid_host_inventory_is_not_treated_as_empty(self):
        self.daemon.mode = "invalid-routes"
        with self.assertRaisesRegex(network.NetworkError, "invalid JSON"):
            self.reserve()
        self.assertEqual(self.daemon.creates, 0)

    def test_missing_route_destination_is_refused(self):
        self.daemon.routes.append({"dev": "vpn0"})
        with self.assertRaises(network.NetworkError):
            self.reserve()
        self.assertEqual(self.daemon.creates, 0)

    def test_missing_ipam_is_refused(self):
        self.daemon.networks["f" * 64] = {"Id": "f" * 64}
        with self.assertRaisesRegex(network.NetworkError, "missing Docker IPAM"):
            self.reserve()
        self.assertEqual(self.daemon.creates, 0)

    def test_overlap_race_rechecks_and_chooses_another_subnet(self):
        self.daemon.mode = "race"
        self.reserve()
        self.assertEqual(self.daemon.creates, 2)
        self.assertEqual(json.loads(self.receipt.read_text())["subnet"], "10.244.1.0/24")
        self.assertEqual(sum(c[:3] == ["docker", "network", "ls"] for c in self.daemon.calls), 2)

    def test_overlap_retry_is_bounded(self):
        self.daemon.mode = "always-race"
        with self.assertRaisesRegex(network.NetworkError, "eight races"):
            self.reserve()
        self.assertEqual(self.daemon.creates, 8)

    def test_permission_failure_is_not_retried(self):
        self.daemon.mode = "permission"
        with self.assertRaisesRegex(network.CommandError, "permission denied"):
            self.reserve()
        self.assertEqual(self.daemon.creates, 1)
        self.release()
        self.assertEqual(self.daemon.removes, [])

    def test_lost_reply_reconciles_own_network_without_second_create(self):
        self.daemon.mode = "lost-reply"
        self.reserve()
        self.assertEqual(self.daemon.creates, 1)
        self.release()
        self.assertEqual(len(self.daemon.removes), 1)

    def test_timeout_after_create_reconciles_own_network(self):
        self.daemon.mode = "timeout-after-create"
        self.reserve()
        self.assertEqual(self.daemon.creates, 1)

    def test_interrupted_create_retains_identity_for_cleanup(self):
        self.daemon.mode = "interrupt-after-create"
        with self.assertRaises(KeyboardInterrupt):
            self.reserve()
        self.release()
        self.assertEqual(len(self.daemon.removes), 1)

    def test_invalid_create_reply_retains_intent_for_cleanup(self):
        self.daemon.mode = "bad-id"
        with self.assertRaisesRegex(network.NetworkError, "full network ID"):
            self.reserve()
        self.release()
        self.assertEqual(len(self.daemon.removes), 1)

    def test_host_route_change_after_create_is_refused_and_can_be_cleaned(self):
        self.daemon.mode = "host-race"
        with self.assertRaisesRegex(network.NetworkError, "host route changed"):
            self.reserve()
        self.release()
        self.assertEqual(len(self.daemon.removes), 1)

    def test_existing_receipt_is_never_overwritten_or_adopted(self):
        self.reserve()
        before = self.receipt.read_bytes()
        with self.assertRaises(FileExistsError):
            self.reserve("c" * 32)
        with self.assertRaisesRegex(network.NetworkError, "ownership"):
            self.release("c" * 32)
        self.assertEqual(self.receipt.read_bytes(), before)
        self.assertEqual(self.daemon.removes, [])

    def test_changed_identity_or_ownership_is_not_removed(self):
        identity = self.reserve()
        original = self.daemon.networks[identity]
        for key, value in [("Name", "foreign"), ("Id", "c" * 64), ("Driver", "overlay"), ("Labels", {}), ("IPAM", {"Config": []})]:
            with self.subTest(key=key):
                self.daemon.networks[identity] = dict(original, **{key: value})
                with self.assertRaises(network.NetworkError):
                    self.release()
                self.assertEqual(self.daemon.removes, [])
        self.daemon.networks[identity] = original
        self.release()

    def test_active_endpoints_fail_closed_with_receipt_retained(self):
        self.reserve()
        self.daemon.mode = "active-endpoints"
        with self.assertRaisesRegex(network.NetworkError, "active endpoints"):
            self.release()
        self.assertEqual(json.loads(self.receipt.read_text())["status"], "reserved")
        self.assertEqual(len(self.daemon.networks), 1)

    def test_symlink_receipt_cannot_authorize_cleanup(self):
        self.reserve()
        real = self.receipt.with_name("real.json")
        self.receipt.rename(real)
        self.receipt.symlink_to(real)
        with self.assertRaisesRegex(network.NetworkError, "symlink"):
            self.release()
        self.assertEqual(self.daemon.removes, [])

    def test_missing_receipt_does_not_touch_docker(self):
        self.release()
        self.assertEqual(self.daemon.calls, [])

    def test_incomplete_docker_inventory_is_refused(self):
        self.daemon.networks["f" * 64] = {"Id": "f" * 64}
        with patch.object(network, "json_command", return_value=[]), self.assertRaisesRegex(network.NetworkError, "incomplete"):
            network.occupied_prefixes()

    def test_docker_access_failure_is_not_an_empty_inventory(self):
        with patch.object(network, "command", side_effect=network.CommandError("permission denied")):
            with self.assertRaisesRegex(network.NetworkError, "permission denied"):
                self.reserve()
        self.assertEqual(self.daemon.creates, 0)

    def test_foreign_namesake_is_not_adopted_after_create_failure(self):
        self.daemon.networks["f" * 64] = {"Id": "f" * 64, "Name": f"edufy-suite-{RUN}-{TOKEN[:12]}",
                                         "Driver": "bridge", "Labels": {}, "IPAM": {"Config": [{"Subnet": "10.245.0.0/24"}]}}
        self.daemon.mode = "permission"
        with self.assertRaisesRegex(network.NetworkError, "exact run ownership"):
            self.reserve()
        with self.assertRaisesRegex(network.NetworkError, "exact run ownership"):
            self.release()
        self.assertEqual(self.daemon.removes, [])


if __name__ == "__main__":
    unittest.main()
