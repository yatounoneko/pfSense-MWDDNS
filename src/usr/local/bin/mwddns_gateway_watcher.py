#!/usr/local/bin/python3.11
# SPDX-License-Identifier: Apache-2.0
#
# mwddns_gateway_watcher.py – Part of pfSense-MWDDNS
# Copyright 2026 yatounoneko
#
# Adapted from gateway_watcher.py in psych0d0g/pfSense-MWAN-DDNS
# Original: https://github.com/psych0d0g/pfSense-MWAN-DDNS
# Original license: Apache License 2.0
#
# Modifications:
# - Refactored into BasePlatform / PfSensePlatform class hierarchy
# - Replaced file I/O with DpingerReader socket abstraction
# - Integrated with MWDDNS update pipeline (mwddns_cron.php)
# - Extended exception handling, structured logging, and CLI argument support
# - Removed PHP-based hook scripts; replaced by this standalone daemon
#
# Licensed under the Apache License, Version 2.0 (the "License");
# you may not use this file except in compliance with the License.
# You may obtain a copy of the License at
#
#     http://www.apache.org/licenses/LICENSE-2.0
#
# Unless required by applicable law or agreed to in writing, software
# distributed under the License is distributed on an "AS IS" BASIS,
# WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
# See the License for the specific language governing permissions and
# limitations under the License.
"""
mwddns_gateway_watcher.py – Gateway/Interface health watcher for MWDDNS

Implements the same detection flow as
https://raw.githubusercontent.com/yatounoneko/pfSense-MWAN-DDNS/refs/heads/main/gateway_watcher.py:
  * Read per-gateway thresholds from /conf/config.xml
  * Poll dpinger socket outputs for latency/loss
  * Track selected WAN address/link transitions and pending grace deadlines
  * Trigger the regular updater on change or expiry
Detection and triggering are handled entirely in Python; legacy PHP-based hook
scripts have been removed.
"""

import argparse
import glob
import ipaddress
import json
import os
import math
import re
import select
import signal
import socket
import subprocess
import tempfile
import time
import xml.etree.ElementTree as ET
from typing import Dict

MWDDNS_CRON_PATH = "/usr/local/bin/mwddns_cron.php"
PHP_BIN = "/usr/local/bin/php"
POLL_INTERVAL_SECONDS = 5
HEARTBEAT_PATH = "/var/run/mwddns_watcher.health.json"
METADATA_PATH = "/var/run/mwddns/metadata.json"
MAX_SNAPSHOT_BYTES = 2 * 1024 * 1024
RECHECK_RETRY_SECONDS = 30
UPDATER_BUSY = 75  # EX_TEMPFAIL from mwddns_cron.php when the operation lock is held.


def due_rechecks(now):
    """PHP hrtime and time.monotonic share the system monotonic clock."""
    try:
        if os.path.islink(METADATA_PATH) or not os.path.isfile(METADATA_PATH):
            return set()
        with open(METADATA_PATH, "rb") as stream:
            raw = stream.read(MAX_SNAPSHOT_BYTES + 1)
        if len(raw) > MAX_SNAPSHOT_BYTES:
            return set()
        entries = json.loads(raw)
    except (OSError, ValueError, RecursionError):
        return set()
    due = set()
    if isinstance(entries, dict):
        for key, entry in entries.items():
            if isinstance(entry, dict) and re.fullmatch(r"[0-9a-f]{64}", key):
                deadline = entry.get("recheck_at")
                if type(deadline) in (int, float) and 0 < deadline <= now:
                    due.add((key, deadline))
    return due


def selected_devices(root):
    """Collect enabled devices and address families selected by DDNS rules."""
    devices = {node.tag: node.findtext("if", "").strip() for node in root.findall("interfaces/*")
               if node.find("enable") is not None}
    selected = {}
    for rule in root.findall("mwddns/rule"):
        types = {"A", "AAAA"}.intersection((rule.findtext("record_types", "").strip() or "A").split())
        for name in rule.findtext("interfaces", "").split():
            device = devices.get(name)
            if device and types:
                selected.setdefault(device, set()).update(types)
    return selected


def read_ifconfig():
    """One bounded read for all devices. Never use an incomplete listing."""
    try:
        with subprocess.Popen(["/sbin/ifconfig", "-a"], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                              stderr=subprocess.DEVNULL, env={"LC_ALL": "C"}) as process:
            try:
                deadline = time.monotonic() + 1
                output = bytearray()
                while len(output) <= MAX_SNAPSHOT_BYTES:
                    remaining = deadline - time.monotonic()
                    if remaining <= 0 or not select.select([process.stdout], [], [], remaining)[0]:
                        return None
                    chunk = os.read(process.stdout.fileno(), 65536)
                    if not chunk:
                        if process.wait(timeout=max(0, deadline - time.monotonic())) == 0:
                            return output.decode("ascii", "replace")
                        return None
                    output.extend(chunk)
            finally:
                if process.poll() is None:
                    process.kill()
    except (OSError, ValueError, subprocess.SubprocessError):
        pass
    return None


def interface_snapshot(selected):
    """Keep only selected device presence, link state and addresses in memory."""
    if not selected:
        return set()
    output = read_ifconfig()
    if not output:
        return None
    state = set()
    device = None
    saw_header = False
    for line in output.splitlines():
        if line and not line[0].isspace():
            name, marker, flags = line.partition(": flags=")
            if not marker:
                return None
            saw_header = True
            device = name if name in selected else None
            if device:
                state.add((device, "up", "UP" in flags.partition("<")[2].partition(">")[0].split(",")))
            continue
        if not device:
            continue
        fields = line.split()
        if not fields:
            continue
        if len(fields) == 1 and fields[0] in ("inet", "inet6", "status:"):
            return None
        if fields[0] == "status:":
            state.add((device, "status", " ".join(fields[1:])))
        family = {"inet": "A", "inet6": "AAAA"}.get(fields[0])
        if family in selected[device]:
            try:
                parser = ipaddress.IPv4Address if family == "A" else ipaddress.IPv6Address
                address = parser(fields[1].partition("%")[0])
            except ValueError:
                return None
            state.add((device, family, address))
    return state if saw_header else None


def write_heartbeat(phase="polling"):
    """Best-effort, atomic, credential-free liveness evidence; no DNS effects."""
    temporary = None
    try:
        descriptor, temporary = tempfile.mkstemp(prefix="mwddns-heartbeat-", dir="/var/run")
        with os.fdopen(descriptor, "w", encoding="ascii") as stream:
            json.dump({"pid": os.getpid(), "monotonic": time.monotonic(), "phase": phase}, stream)
            stream.write("\n")
        os.replace(temporary, HEARTBEAT_PATH)
    except OSError:
        # A full runtime filesystem must not stop gateway monitoring.
        pass
    finally:
        if temporary is not None:
            try:
                os.unlink(temporary)
            except OSError:
                pass


def stop_requested(signum, frame):
    raise SystemExit(0)


class BasePlatform:
    """Abstract platform interface (mirrors reference gateway_watcher)."""

    selected = None

    def get_gateway_monitoring_thresholds(self) -> Dict[str, Dict[str, int]]:
        raise NotImplementedError

    def get_gateway_statuses(self, thresholds: Dict[str, Dict[str, int]]) -> Dict[str, str]:
        raise NotImplementedError


class PfSensePlatform(BasePlatform):
    """pfSense-specific implementation matching the reference watcher."""

    def get_gateway_monitoring_thresholds(self) -> Dict[str, Dict[str, int]]:
        thresholds: Dict[str, Dict[str, int]] = {}
        try:
            tree = ET.parse("/conf/config.xml")
            root = tree.getroot()
            self.selected = selected_devices(root)
            gateways_config = root.find(".//gateways")
            defaults = {
                "latencyhigh": gateways_config.findtext("latencyhigh", "500") if gateways_config is not None else "500",
                "losshigh": gateways_config.findtext("losshigh", "20") if gateways_config is not None else "20",
            }
            def threshold(value, default, maximum=float("inf")):
                try:
                    number = float(value)
                    return number if math.isfinite(number) and 0 < number <= maximum else default
                except (TypeError, ValueError):
                    return default

            defaults = {
                "latencyhigh": threshold(defaults["latencyhigh"], 500),
                "losshigh": threshold(defaults["losshigh"], 20, 100),
            }
            thresholds[""] = defaults
            for gw_item in root.findall(".//gateways/gateway_item"):
                gw_name = gw_item.findtext("name")
                if gw_name:
                    thresholds[gw_name] = {
                        "latencyhigh": threshold(gw_item.findtext("latencyhigh"), defaults["latencyhigh"]),
                        "losshigh": threshold(gw_item.findtext("losshigh"), defaults["losshigh"], 100),
                    }
        except Exception as e:
            print(f"[{time.ctime()}] WATCHER ERROR: Could not parse gateway monitoring thresholds: {e}")
        return thresholds

    def get_gateway_statuses(self, thresholds: Dict[str, Dict[str, int]]) -> Dict[str, str]:
        statuses: Dict[str, str] = {}
        for socket_path in glob.glob("/var/run/dpinger_*.sock"):
            fallback = os.path.basename(socket_path)[8:].split("~", 1)[0]
            gateway_name = fallback.removesuffix(".sock")
            status = "unknown"
            try:
                deadline = time.monotonic() + 2
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as connection:
                    connection.settimeout(2)
                    connection.connect(socket_path)
                    data = bytearray()
                    while b"\n" not in data:
                        remaining = deadline - time.monotonic()
                        if remaining <= 0 or len(data) >= 4096:
                            raise ValueError("Incomplete dpinger report")
                        connection.settimeout(remaining)
                        chunk = connection.recv(4096 - len(data))
                        if not chunk:
                            break
                        data.extend(chunk)
                parts = data.decode("ascii").strip().split()
                if len(data) >= 4096 or len(parts) != 4 or not re.fullmatch(r"[A-Za-z0-9_.:-]+", parts[0]):
                    raise ValueError("Invalid dpinger report")
                latency_us, deviation_us, loss_pct = map(float, parts[1:])
                if not all(math.isfinite(value) and value >= 0 for value in (latency_us, deviation_us, loss_pct)):
                    raise ValueError("Invalid dpinger measurements")
                if loss_pct > 100:
                    raise ValueError("Invalid packet loss")
                gateway_name = parts[0]  # Also handles pfSense's hashed socket names.
                limits = thresholds.get(gateway_name, thresholds.get("", {}))
                latency_high = limits.get("latencyhigh", 500)
                loss_high = limits.get("losshigh", 20)
                status = "online" if latency_us / 1000 < latency_high and loss_pct < loss_high else "down"
            except (OSError, ValueError, UnicodeError):
                # A missing/unreadable socket is not evidence that a WAN is down.
                pass
            if gateway_name in statuses and statuses[gateway_name] != status:
                statuses[gateway_name] = "unknown"
            else:
                statuses[gateway_name] = status
        return statuses

class GatewayWatcher:
    def __init__(self, platform: BasePlatform, updater_script: str, poll_interval: int = POLL_INTERVAL_SECONDS):
        self.platform = platform
        self.updater_script = updater_script
        self.poll_interval = poll_interval
        self.previous_statuses = None
        self.previous_interfaces = None
        self.retry_after = {}
        self.retry_change_at = None

    def _run_updater(self, recheck_only=False) -> int | None:
        if not os.path.exists(self.updater_script):
            print(f"[{time.ctime()}] WATCHER WARNING: updater script {self.updater_script} not found; skipping.")
            return
        process = None
        command = [PHP_BIN, self.updater_script]
        if recheck_only:
            command.append("--recheck")
        write_heartbeat("updating")
        try:
            process = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL)
            result = process.wait(timeout=120)
            if result == UPDATER_BUSY:
                print(f"[{time.ctime()}] MWDDNS is busy. Will retry.")
                return result
            if result != 0:
                raise subprocess.CalledProcessError(result, command)
            print(f"[{time.ctime()}] Triggered MWDDNS updater.")
        except Exception as e:
            print(f"[{time.ctime()}] WATCHER ERROR: Failed to execute updater: {e}")
        finally:
            # Stop/upgrade must not leave an orphaned PHP updater behind.
            if process is not None and process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=3)
            write_heartbeat()

    def poll(self) -> None:
        thresholds = self.platform.get_gateway_monitoring_thresholds()
        statuses = self.platform.get_gateway_statuses(thresholds)
        changed = self.previous_statuses is not None and statuses != self.previous_statuses
        self.previous_statuses = statuses
        interfaces = interface_snapshot(self.platform.selected)
        if interfaces is not None:
            changed |= self.previous_interfaces is not None and interfaces != self.previous_interfaces
            self.previous_interfaces = interfaces
        write_heartbeat()

        now = time.monotonic()
        due = due_rechecks(now)
        # A busy lock on the first loss can prevent PHP from saving any deadline.
        changed |= self.retry_change_at is not None and now >= self.retry_change_at
        # A failed/busy updater can leave an expired deadline in place. Throttle
        # that deadline only, so another rule or a real transition still runs.
        self.retry_after = {key: until for key, until in self.retry_after.items() if until > now}
        if changed or due.difference(self.retry_after):
            result = self._run_updater(recheck_only=not changed)
            retry = time.monotonic() + RECHECK_RETRY_SECONDS
            if changed:
                self.retry_change_at = retry if result == UPDATER_BUSY else None
            self.retry_after.update(dict.fromkeys(due, retry))

    def start(self) -> None:
        write_heartbeat()
        print(f"[{time.ctime()}] Gateway state watcher started. Polling every {self.poll_interval} seconds.")
        while True:
            self.poll()
            time.sleep(self.poll_interval)


def main() -> None:
    parser = argparse.ArgumentParser(description="pfSense gateway state watcher daemon for MWDDNS")
    parser.add_argument(
        "--updater",
        default=MWDDNS_CRON_PATH,
        help="Path to the updater script to invoke on state changes or grace expiry (default: /usr/local/bin/mwddns_cron.php)",
    )
    parser.add_argument(
        "--interval",
        type=int,
        default=POLL_INTERVAL_SECONDS,
        help=f"Polling interval in seconds (default: {POLL_INTERVAL_SECONDS})",
    )
    args = parser.parse_args()

    signal.signal(signal.SIGTERM, stop_requested)
    signal.signal(signal.SIGINT, stop_requested)

    platform = PfSensePlatform()
    watcher = GatewayWatcher(platform, args.updater, poll_interval=max(1, args.interval))
    watcher.start()


if __name__ == "__main__":
    main()
