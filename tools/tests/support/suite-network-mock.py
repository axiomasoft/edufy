"""Stateful Docker/IP fixtures shared by the real suite shell regression tests."""

import json
import os
from pathlib import Path
import sys
import uuid


state_path = Path(os.environ["MOCK_NETWORK_STATE"])
foreign = {"Id": "f" * 64, "Name": "foreign-network", "Driver": "bridge", "Labels": {},
           "Options": {}, "IPAM": {"Config": [{"Subnet": "10.244.0.0/24", "Gateway": "10.244.0.1"}]}}
state = json.loads(state_path.read_text()) if state_path.exists() else {foreign["Id"]: foreign}
tool, *args = sys.argv[1:]
if tool == "ip":
    assert args == ["-j", "-4", "route", "show", "table", "all"]
    routes = [{"dst": "default"}, {"dst": "10.244.1.0/24", "table": "local", "dev": "host0"}]
    routes += [{"dst": n["IPAM"]["Config"][0]["Subnet"], "dev": "br-" + n["Id"][:12]} for n in state.values()]
    print(json.dumps(routes))
    sys.exit(0)

assert tool == "docker" and args[0] == "network"
verb, *rest = args[1:]
if verb == "ls":
    print("\n".join(state))
elif verb == "inspect":
    rows = []
    for identity in rest:
        matches = [n for n in state.values() if n["Id"] == identity or n["Name"] == identity]
        if len(matches) != 1:
            print(f"Error response from daemon: network {identity} not found", file=sys.stderr)
            sys.exit(1)
        rows += matches
    print(json.dumps(rows))
elif verb == "create":
    if os.environ.get("MOCK_NETWORK_CREATE_EXIT"):
        print("permission denied", file=sys.stderr)
        sys.exit(int(os.environ["MOCK_NETWORK_CREATE_EXIT"]))
    subnet = rest[rest.index("--subnet") + 1]
    labels = dict(arg.split("=", 1) for index, arg in enumerate(rest) if index and rest[index - 1] == "--label")
    identity = uuid.uuid4().hex + uuid.uuid4().hex
    state[identity] = {"Id": identity, "Name": rest[-1], "Driver": "bridge", "Labels": labels, "Options": {},
                       "IPAM": {"Config": [{"Subnet": subnet, "Gateway": subnet.split("/")[0][:-1] + "1"}]}}
    print(identity)
elif verb == "remove":
    assert len(rest) == 1 and rest[0] != foreign["Id"], "foreign network must never be removed"
    if os.environ.get("MOCK_NETWORK_REMOVE_EXIT"):
        print("network has active endpoints", file=sys.stderr)
        sys.exit(int(os.environ["MOCK_NETWORK_REMOVE_EXIT"]))
    assert rest[0] in state
    del state[rest[0]]
else:
    raise AssertionError(args)
state_path.write_text(json.dumps(state))
