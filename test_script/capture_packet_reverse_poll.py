#!/usr/bin/env python3
"""Capture one scheduled AX/IP reverse poll from a running CM-Fido worker."""
import argparse
import datetime
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import shutil
import signal
import socket
import subprocess
import sys
import tarfile
import tempfile
import time


WP_CONFIG = r"""
$peer = getenv('CM_FIDO_CAPTURE_PEER');
$call = getenv('CM_FIDO_CAPTURE_PARTNER');
$config = get_option('cm_fido_packet_mail_config', []);
$status = get_option('cm_fido_packet_forwarding_status', []);
$maps = [];
foreach (($config['port1']['maps'] ?? []) as $map) {
    if (!empty($map['enabled']) && strtoupper((string) $map['callsign']) === $peer) {
        $maps[] = array_intersect_key($map, array_flip(['callsign','address','protocol','port','source_port']));
    }
}
$cards = [];
foreach (CM_FIDO_Packet_Mail_Settings::configured_outgoing_routes() as $row) {
    if (!empty($row['enabled']) && strtoupper((string) $row['callsign']) === $call) {
        $cards[] = array_intersect_key($row, array_flip([
            'callsign','enabled','netrom_mailbox','request_reverse','reverse_interval',
            'interval','incoming_timeout','times','fbb_blocked','allow_binary','use_b1',
            'use_b2','max_block','send_new_without_poll',
        ]));
    }
}
echo wp_json_encode([
    'nodecall' => $config['nodecall'] ?? '',
    'bbs_destination' => $config['bbs_appl_call'] ?? '',
    'maps' => $maps, 'cards' => $cards,
    'udp_listeners' => array_values(array_map(static function ($row) { return (int) ($row['port'] ?? 0); }, $config['port1']['udp_ports'] ?? [])),
    'status_peer' => $status['partners'][$call]['peer'] ?? null,
    'next_poll' => $status['partners'][$call]['next_poll'] ?? null,
], JSON_THROW_ON_ERROR);
"""


def command(*args, env=None):
    return subprocess.run(args, check=True, stdout=subprocess.PIPE,
                          text=True, env=env, timeout=30).stdout.strip()


def utc_now():
    return datetime.datetime.now(datetime.timezone.utc).isoformat()


def option(argv, name, default):
    prefix = "--" + name + "="
    return next((arg[len(prefix):] for arg in argv if arg.startswith(prefix)), default)


def installed_worker(unit):
    pid = int(command("systemctl", "show", unit, "-p", "MainPID", "--value"))
    if pid <= 0:
        raise ValueError(f"{unit} has no running main process")
    argv = [os.fsdecode(arg) for arg in Path(f"/proc/{pid}/cmdline").read_bytes().split(b"\0")]
    worker = next((Path(arg) for arg in argv if arg.endswith("/cm-fido-axip-worker.php")), None)
    if worker is None:
        raise ValueError(f"PID {pid} is not running cm-fido-axip-worker.php")
    return pid, argv, worker


def settings(args, argv, worker):
    wp_path = args.wp_path or option(argv, "wp-path", None)
    if not wp_path:
        wp_path = next((str(parent) for parent in worker.parents
                        if (parent / "wp-load.php").is_file()), None)
    if not wp_path:
        raise ValueError("Cannot locate wp-load.php. Supply --wp-path.")
    user = command("systemctl", "show", args.unit, "-p", "User", "--value") or "root"
    wp = shutil.which("wp")
    if wp is None:
        raise ValueError("WP-CLI (wp) was not found in PATH")
    env = dict(os.environ, CM_FIDO_CAPTURE_PEER=args.peer,
               CM_FIDO_CAPTURE_PARTNER=args.partner)
    invocation = ["runuser", "-u", user, "--", wp, f"--path={wp_path}"]
    if user == "root":
        invocation.append("--allow-root")
    config = json.loads(command(*invocation, "eval", WP_CONFIG, env=env))
    if len(config["maps"]) != 1 or len(config["cards"]) != 1:
        raise ValueError("Expected exactly one enabled MAP for --peer and one enabled card for --partner")
    row, card = config["maps"][0], config["cards"][0]
    protocol = str(row.get("protocol", "")).strip().upper()
    if protocol not in ("", "UDP"):
        raise ValueError("This capture supports raw AX/IP and AX/UDP MAPs")
    if protocol == "UDP":
        ports = {int(port or 0) for port in (*config["udp_listeners"], row.get("port"), row.get("source_port"))}
        ports = sorted(port for port in ports if 0 < port <= 65535)
        if not ports:
            raise ValueError("No UDP port found for the MAP or local listener")
        config["capture_filter_transport"] = "udp and (" + " or ".join(f"port {port}" for port in ports) + ")"
    else:
        config["capture_filter_transport"] = "ip proto 93"
    if not all(card.get(key) in (True, 1, "1") for key in ("netrom_mailbox", "request_reverse", "fbb_blocked")):
        raise ValueError("The enabled card must use NET/ROM mailbox, reverse polling, and blocked FBB")
    if config["status_peer"] and config["status_peer"] != args.peer:
        raise ValueError(f"The worker reports a different peer for that card: {config['status_peer']}")
    addresses = sorted({str(ipaddress.IPv4Address(result[4][0]))
                        for result in socket.getaddrinfo(row["address"], None, socket.AF_INET)})
    if not addresses:
        raise ValueError("The MAP host did not resolve to IPv4")
    config["capture_ipv4"] = addresses
    return config


def watch(log, events, peer, capture, deadline):
    started = False
    outcome = "timed_out_without_reverse_poll"
    with events.open("w", encoding="utf-8") as output:
        while time.monotonic() < deadline and capture.poll() is None:
            line = log.readline()
            if not line:
                time.sleep(0.1)
                continue
            if not line.endswith(b"\n"):
                log.seek(log.tell() - len(line))
                time.sleep(0.1)
                continue
            try:
                event = json.loads(line)
            except (UnicodeError, ValueError):
                continue
            if not isinstance(event, dict) or peer not in (event.get("peer"), event.get("source_callsign")):
                continue
            output.write(json.dumps(event) + "\n")
            name = event.get("event", "")
            if name == "packet_fbb_outbound_session_started" and event.get("reverse_poll"):
                started = True
                outcome = "reverse_poll_started_without_end_marker"
                print(f"Reverse poll started at {event.get('time', '?')}", flush=True)
            if started and name in ("packet_fbb_outbound_session_failed", "packet_fbb_reverse_fq_received",
                                    "packet_fbb_remote_quit", "packet_fbb_remote_finished"):
                # Give the peer and worker a brief interval to finish the close.
                outcome = name
                deadline = min(deadline, time.monotonic() + 3)
    if capture.poll() is not None:
        return f"tcpdump_exited_{capture.returncode}"
    return outcome


def main(default_peer="N2NOV-7"):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--peer", default=default_peer, type=str.upper, help="Enabled AX/IP or AX/UDP MAP callsign")
    parser.add_argument("--partner", type=str.upper, help="Forwarding card identity (defaults to base MAP call)")
    parser.add_argument("--unit", default="cm-fido-axip.service")
    parser.add_argument("--wp-path", help="WordPress root when it cannot be inferred from the worker")
    parser.add_argument("--seconds", type=int, default=1200, help="Maximum wait (default: 1200 seconds)")
    parser.add_argument("--output-dir", default="/var/tmp")
    args = parser.parse_args()
    args.partner = args.partner or args.peer.split("-", 1)[0]
    if os.geteuid() != 0 or args.seconds <= 0:
        parser.error("Run with sudo and give a positive --seconds value")

    dump = shutil.which("tcpdump")
    if dump is None:
        parser.error("Install tcpdump before capturing")
    os.umask(0o077)
    pid, argv, worker = installed_worker(args.unit)
    config = settings(args, argv, worker)
    log_path = Path(option(argv, "log", "/var/lib/cm-fido-packet/axip.jsonl"))
    if not log_path.is_absolute():
        log_path = Path(os.readlink(f"/proc/{pid}/cwd")) / log_path

    output_dir = Path(args.output_dir).resolve()
    directory = Path(tempfile.mkdtemp(prefix="cm-fido-reverse-", dir=output_dir))
    started = utc_now()
    print(f"Capturing {args.peer}. Files: {directory}", flush=True)
    host_filter = " or ".join(f"host {address}" for address in config["capture_ipv4"])
    with log_path.open("rb") as log, (directory / "tcpdump.log").open("w") as diagnostics:
        log.seek(0, os.SEEK_END)
        capture = subprocess.Popen([dump, "-i", "any", "-nn", "-s", "0", "-U", "-c", "20000",
                                    "-w", str(directory / "reverse-poll.pcap"),
                                    f"{config['capture_filter_transport']} and ({host_filter})"],
                                   stdout=subprocess.DEVNULL, stderr=diagnostics)
        try:
            outcome = watch(log, directory / "peer-events.jsonl", args.peer, capture,
                            time.monotonic() + args.seconds)
        except KeyboardInterrupt:
            outcome = "capture_stopped_manually"
        finally:
            if capture.poll() is None:
                capture.send_signal(signal.SIGINT)
                try:
                    capture.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    capture.kill()
                    capture.wait()

    metadata = {
        "capture_started_utc": started, "capture_finished_utc": utc_now(),
        "outcome": outcome, "worker_unit": args.unit, "worker_pid_at_start": pid,
        "worker_pid_at_finish": command("systemctl", "show", args.unit, "-p", "MainPID", "--value"),
        "worker_log": str(log_path), "configuration": config,
        "installed_file_sha256": {
            name: hashlib.sha256((worker.parent / name).read_bytes()).hexdigest()
            for name in (worker.name, "cm-fido-ax25-fbb-forwarder.php", "class-cm-fido-netrom-terminal-circuit.php")
            if (worker.parent / name).is_file()
        },
    }
    (directory / "config-and-result.json").write_text(json.dumps(metadata, indent=2) + "\n", encoding="utf-8")
    archive = directory.with_suffix(".tar.gz")
    with tarfile.open(archive, "w:gz") as bundle:
        bundle.add(directory, arcname=directory.name)
    print(f"Outcome: {outcome}\nUpload: {archive}")
    print("The full packet capture may contain mailbox data. Share it privately.")


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, ValueError, subprocess.SubprocessError) as error:
        sys.exit(f"Capture failed: {error}")
