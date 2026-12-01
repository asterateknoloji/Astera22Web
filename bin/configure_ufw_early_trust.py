#!/usr/bin/env python3
"""Install Astera trusted-network rules before UFW's INVALID packet drop."""

from __future__ import annotations

import argparse
import ipaddress
import json
import os
import subprocess
import tempfile
from pathlib import Path


START = "# ASTERA EARLY TRUST START"
END = "# ASTERA EARLY TRUST END"
ANCHOR = "# quickly process packets for which we already have a connection"
BEFORE_RULES = Path("/etc/ufw/before.rules")


def normalized_networks(values: list[str]) -> list[str]:
    networks: set[str] = set()
    for value in values:
        network = ipaddress.ip_network(value, strict=False)
        if network.version != 4:
            continue
        networks.add(str(network))
    return sorted(networks)


def connected_private_networks() -> list[str]:
    output = subprocess.check_output(
        ["ip", "-j", "-4", "route", "show", "proto", "kernel", "scope", "link"],
        text=True,
    )
    networks: set[str] = set()
    for route in json.loads(output):
        destination = str(route.get("dst", ""))
        if not destination or destination == "default":
            continue
        network = ipaddress.ip_network(destination, strict=False)
        if network.is_private:
            networks.add(str(network))
    return sorted(networks)


def build_block(management: list[str], sip: list[str]) -> str:
    lines = [
        START,
        "# Explicitly trusted traffic must be accepted before UFW drops",
        "# conntrack INVALID packets on asymmetric/NAT PBX paths.",
    ]
    for network in connected_private_networks():
        lines.append(
            f"-A ufw-before-input -s {network} "
            f"-m comment --comment astera-connected-private -j ACCEPT"
        )
    for network in management:
        lines.append(
            f"-A ufw-before-input -s {network} -p tcp -m multiport "
            "--dports 22,45555,443,5432,10000,8088,8089 "
            "-m comment --comment astera-management-early -j ACCEPT"
        )
    for network in sip:
        lines.append(
            f"-A ufw-before-input -s {network} -p udp -m multiport "
            "--dports 5060,5061,10000:20000 "
            "-m comment --comment astera-sip-media-early -j ACCEPT"
        )
        lines.append(
            f"-A ufw-before-input -s {network} -p tcp -m multiport "
            "--dports 5060,5061,8088,8089 "
            "-m comment --comment astera-sip-signalling-early -j ACCEPT"
        )
    lines.append(END)
    return "\n".join(lines)


def replace_managed_block(content: str, block: str) -> str:
    if START in content:
        before, remainder = content.split(START, 1)
        if END not in remainder:
            raise RuntimeError("UFW Astera managed block is incomplete")
        _, after = remainder.split(END, 1)
        return before.rstrip() + "\n\n" + block + after
    if ANCHOR not in content:
        raise RuntimeError("UFW before.rules anchor was not found")
    return content.replace(ANCHOR, block + "\n\n" + ANCHOR, 1)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--management", action="append", default=[])
    parser.add_argument("--sip", action="append", default=[])
    args = parser.parse_args()

    management = normalized_networks(args.management)
    sip = normalized_networks(args.sip)
    original = BEFORE_RULES.read_text(encoding="utf-8")
    updated = replace_managed_block(original, build_block(management, sip))
    if updated == original:
        return 0

    stat = BEFORE_RULES.stat()
    with tempfile.NamedTemporaryFile(
        mode="w",
        encoding="utf-8",
        dir=BEFORE_RULES.parent,
        prefix=".before.rules.",
        delete=False,
    ) as temporary:
        temporary.write(updated)
        temporary_path = Path(temporary.name)
    os.chmod(temporary_path, stat.st_mode)
    os.chown(temporary_path, stat.st_uid, stat.st_gid)
    os.replace(temporary_path, BEFORE_RULES)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
