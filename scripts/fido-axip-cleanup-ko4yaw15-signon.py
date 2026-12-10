#!/usr/bin/env python3
"""Preview or quarantine the repeated KO4YAW-15 sign-on from queue2.zip."""

import argparse
import base64
import hashlib
import json
import re
import subprocess
import tempfile
from pathlib import Path

FRAME_NAME = re.compile(r"\d{14}-[0-9a-f]{16}\.json")
FRAME_ID = re.compile(rb"\d{14}-[0-9a-f]{16}")
SIGNON_SHA256 = "8f24966933e8f2452d3db8a5d65831433126d5501263d9ef89a5c7d2d9eef89d"
SNAPSHOT_LAST_ID_PREFIX = "20261210004114"


def is_old_signon(path):
    if (path.is_symlink() or not path.is_file() or not FRAME_NAME.fullmatch(path.name)
            or path.name[:14] > SNAPSHOT_LAST_ID_PREFIX):
        return False
    record = json.loads(path.read_bytes())
    if (record.get("peer_callsign") != "KO4YAW-15"
            or record.get("source") != "KO4YAW-15"
            or record.get("destination") != "KO4YAW-7"
            or record.get("digipeaters") or record.get("processed_at")):
        return False
    frame = base64.b64decode(record["frame_base64"], validate=True)
    return (len(frame) == 76 and frame[14] & 1 == 0 and frame[15] == 0xF0
            and hashlib.sha256(frame[16:]).hexdigest() == SIGNON_SHA256)


def require_stopped_worker():
    result = subprocess.check_output([
        "systemctl", "show", "cm-fido-axip.service", "-p", "LoadState",
        "-p", "ActiveState", "-p", "SubState", "-p", "MainPID",
    ], text=True)
    properties = dict(line.split("=", 1) for line in result.splitlines())
    if (properties.get("LoadState") != "loaded" or properties.get("ActiveState") != "inactive"
            or properties.get("SubState") != "dead" or properties.get("MainPID") != "0"):
        raise SystemExit("Stop cm-fido-axip.service before applying cleanup.")
    process = subprocess.run(["pgrep", "-f", r"[c]m-fido-axip-worker\.php"], check=False)
    if process.returncode != 1:
        raise SystemExit("Could not verify that all AX/IP worker processes are stopped.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--spool", type=Path, default=Path("/var/lib/cm-fido-packet/ax25-inbound"))
    parser.add_argument("--apply", action="store_true", help="Move matches to a sibling quarantine directory")
    args = parser.parse_args()
    spool = args.spool.resolve(strict=True)
    if not spool.is_dir():
        parser.error("--spool must be a directory")
    if args.apply:
        require_stopped_worker()

    referenced = set()
    sessions = spool / ".fbb-sessions"
    for path in sessions.glob("*.json"):
        referenced.update(FRAME_ID.findall(path.read_bytes()))

    matches = []
    protected = 0
    for path in spool.glob("*.json"):
        if is_old_signon(path):
            if path.stem.encode() in referenced:
                protected += 1
            else:
                matches.append(path)
    print(f"Eligible sign-on records: {len(matches)}. Referenced records left in place: {protected}.")
    if not args.apply or not matches:
        return

    destination = Path(tempfile.mkdtemp(prefix="ax25-signon-quarantine-", dir=spool.parent))
    print(f"Quarantine: {destination}", flush=True)
    moved = 0
    for path in matches:
        if is_old_signon(path):
            path.rename(destination / path.name)
            moved += 1
    print(f"Moved {moved} records.")


if __name__ == "__main__":
    main()
