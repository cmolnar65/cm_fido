#!/usr/bin/env python3
"""Exercise the cm_fido AX/IP AX.25 connect -> IDMSG -> BBS exchange.

Run on KO4YAW-15:
  python3 axip_bbs_session_probe.py --host 199.231.184.112

This sends raw AX.25 frames in the AX/IP UDP datagrams on port 10093. It does
not use the BPQ Telnet server, change BPQ settings, or send a mail message. The
local UDP port is ephemeral so the script can run while BPQ owns UDP/10093.
It uses the exact configured MAP callsign KO4YAW-15 by default; the WordPress
AX/IP worker replies to the script's observed UDP endpoint for this session.
"""

from __future__ import annotations

import argparse
import re
import socket
import sys
import time
from typing import Optional

FCS_RESIDUE = 0xF0B8


def crc_x25(data: bytes) -> int:
    crc = 0xFFFF
    for byte in data:
        crc ^= byte
        for _ in range(8):
            crc = (crc >> 1) ^ (0x8408 if crc & 1 else 0)
    return crc & 0xFFFF


def with_fcs(frame: bytes) -> bytes:
    fcs = (~crc_x25(frame)) & 0xFFFF
    return frame + bytes((fcs & 0xFF, (fcs >> 8) & 0xFF))


def encode_address(call: str, last: bool, command: bool) -> bytes:
    call = call.upper().strip()
    match = re.fullmatch(r"([A-Z0-9]{1,6})(?:-([0-9]{1,2}))?", call)
    if not match:
        raise ValueError(f"Invalid AX.25 callsign: {call!r}")
    base = match.group(1).ljust(6)
    ssid = int(match.group(2) or "0")
    if ssid > 15:
        raise ValueError("AX.25 SSID must be between 0 and 15")
    result = bytes(ord(ch) << 1 for ch in base)
    ssid_byte = 0x60 | (ssid << 1) | (1 if last else 0)
    if command:
        ssid_byte |= 0x80
    return result + bytes((ssid_byte,))


def make_frame(destination: str, source: str, control: int, *,
               pid: Optional[int] = None, information: bytes = b"",
               command: bool = False) -> bytes:
    # Commands set the destination C bit. Responses set the source C bit.
    body = (
        encode_address(destination, False, command)
        + encode_address(source, True, not command)
        + bytes((control & 0xFF,))
    )
    if pid is not None:
        body += bytes((pid & 0xFF,)) + information
    return with_fcs(body)


def decode_address(field: bytes) -> str:
    base = "".join(chr(byte >> 1) for byte in field[:6]).rstrip()
    ssid = (field[6] >> 1) & 0x0F
    return base + (f"-{ssid}" if ssid else "")


def inspect_frame(datagram: bytes) -> dict:
    if len(datagram) < 17:
        raise ValueError(f"AX.25 datagram too short ({len(datagram)} bytes)")
    if crc_x25(datagram) != FCS_RESIDUE:
        raise ValueError("AX.25 FCS check failed")
    frame = datagram[:-2]
    addresses = []
    offset = 0
    while True:
        if offset + 7 > len(frame) or len(addresses) >= 10:
            raise ValueError("Invalid or unterminated AX.25 address chain")
        field = frame[offset:offset + 7]
        addresses.append(decode_address(field))
        offset += 7
        if field[6] & 1:
            break
    if len(addresses) < 2 or offset >= len(frame):
        raise ValueError("AX.25 frame has no control byte")
    control = frame[offset]
    result = {
        "frame": frame,
        "destination": addresses[0],
        "source": addresses[1],
        "control": control,
        "control_offset": offset,
        "addresses": addresses,
        "pid": None,
        "information": b"",
    }
    if (control & 1) == 0 and len(frame) > offset + 1:
        result["pid"] = frame[offset + 1]
        result["information"] = frame[offset + 2:]
    return result


def control_name(control: int) -> str:
    unmasked = control & 0xEF
    if unmasked == 0x2F:
        return "SABM"
    if unmasked == 0x63:
        return "UA"
    if unmasked == 0x43:
        return "DISC"
    if (control & 1) == 0:
        return f"I N(S)={(control >> 1) & 7} N(R)={(control >> 5) & 7}"
    if (control & 3) == 1:
        names = {0: "RR", 1: "RNR", 2: "REJ", 3: "SREJ"}
        return f"{names.get((control >> 2) & 3, 'S')} N(R)={(control >> 5) & 7}"
    return f"U 0x{control:02X}"


class Probe:
    def __init__(self, args: argparse.Namespace) -> None:
        self.args = args
        self.sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.sock.bind((args.bind, args.source_port))
        self.sock.settimeout(0.25)
        self.local_call = args.source_call.upper()
        self.remote_call = args.destination.upper()
        self.vs = 0
        self.vr = 0
        self.connected = False
        self.bbs_sent = False
        self.prompt_seen = False
        self.transcript = bytearray()
        self.peer = (args.host, args.port)
        try:
            self.expected_source_ips = {
                result[4][0]
                for result in socket.getaddrinfo(args.host, args.port, socket.AF_INET, socket.SOCK_DGRAM)
            }
        except OSError as error:
            self.sock.close()
            raise OSError(f"Could not resolve target host {args.host!r}: {error}") from error
        if not self.expected_source_ips:
            self.sock.close()
            raise OSError(f"Target host {args.host!r} has no IPv4 address")

    @staticmethod
    def show_payload(data: bytes) -> None:
        print(f"  payload ({len(data)} bytes): {data!r}")
        print(f"  payload hex: {data.hex(' ')}")
        text = data.decode("utf-8", "replace")
        if text:
            print(f"  text: {text}")

    def send(self, frame: bytes, label: str) -> None:
        print(f"TX {label} to {self.peer[0]}:{self.peer[1]} "
              f"({len(frame)} bytes incl. FCS): {frame.hex(' ')}")
        sent = self.sock.sendto(frame, self.peer)
        if sent != len(frame):
            raise OSError(f"Short UDP send: {sent}/{len(frame)} bytes")

    def send_rr(self, poll_final: bool = False) -> None:
        control = ((self.vr & 7) << 5) | 0x01 | (0x10 if poll_final else 0)
        self.send(make_frame(self.remote_call, self.local_call, control), "RR")

    def send_bbs(self) -> None:
        command = b"BBS\r"
        control = ((self.vr & 7) << 5) | ((self.vs & 7) << 1)
        self.send(
            make_frame(self.remote_call, self.local_call, control,
                       pid=0xF0, information=command, command=True),
            "BBS application command (PID 0xF0)",
        )
        self.vs = (self.vs + 1) & 7
        self.bbs_sent = True
        print("  BBS bytes sent: 42 42 53 0d  (ASCII BBS followed by CR)")

    def handle_datagram(self, data: bytes) -> None:
        try:
            frame = inspect_frame(data)
        except ValueError as error:
            print(f"RX from UDP source: invalid frame: {error}; raw={data.hex(' ')}")
            return
        control = frame["control"]
        pid = frame["pid"]
        pid_label = "—" if pid is None else f"0x{pid:02X}"
        print(
            f"RX {frame['source']} -> {frame['destination']} "
            f"{control_name(control)} PID={pid_label} "
            f"({len(data)} bytes incl. FCS)"
        )

        if frame["source"] != self.remote_call:
            print(f"  ignored: AX.25 source {frame['source']} is not target {self.remote_call}")
            return
        if frame["destination"].split("-")[0] != self.local_call.split("-")[0]:
            print("  ignored: frame is addressed to a different station")
            return

        unmasked = control & 0xEF
        if unmasked == 0x63:  # UA
            self.connected = True
            return
        if unmasked == 0x43:  # Remote DISC
            self.send(make_frame(self.remote_call, self.local_call, 0x73), "UA for remote DISC")
            self.connected = False
            print("Remote sent DISC.")
            return

        if (control & 1) == 0:  # I frame
            ns = (control >> 1) & 7
            if ns == self.vr:
                self.vr = (self.vr + 1) & 7
            self.send_rr(bool(control & 0x10))
            payload = frame["information"]
            self.show_payload(payload)
            self.transcript.extend(payload)
            if frame["pid"] == 0xF0 and not self.bbs_sent:
                # Send BBS as soon as IDMSG/application text arrives.
                self.send_bbs()
            if re.search(rb"de\s+" + re.escape(self.local_call.split("-")[0].encode()) + rb">",
                         bytes(self.transcript), re.IGNORECASE):
                self.prompt_seen = True
            return

        if (control & 3) == 1:  # Supervisory frame; update our send acknowledgment.
            nr = (control >> 5) & 7
            if nr == self.vs:
                pass
            if control & 0x10:
                self.send_rr(True)

    def run(self) -> int:
        print(f"Local UDP bind: {self.sock.getsockname()[0]}:{self.sock.getsockname()[1]}")
        print(f"AX.25 source: {self.local_call}; destination: {self.remote_call}")
        print("Connect sequence: SABM -> UA/IDMSG -> RR -> BBS -> FBB prompt")
        self.send(
            make_frame(self.remote_call, self.local_call, 0x3F, command=True),
            "SABM",
        )
        deadline = time.monotonic() + self.args.timeout
        while time.monotonic() < deadline:
            try:
                data, source = self.sock.recvfrom(4096)
            except socket.timeout:
                continue
            if source[0] not in self.expected_source_ips or source[1] != self.args.port:
                print(f"RX ignored UDP from unrelated endpoint {source[0]}:{source[1]}")
                continue
            self.handle_datagram(data)
            if not self.connected:
                continue
            if self.prompt_seen:
                print("\nFBB prompt observed; probe completed successfully.")
                self.send(make_frame(self.remote_call, self.local_call, 0x53, command=True),
                          "DISC (clean shutdown)")
                return 0

        if not self.connected:
            print("\nTimed out waiting for UA/AX.25 connection response.", file=sys.stderr)
        elif not self.bbs_sent:
            print("\nConnected, but no PID 0xF0 IDMSG arrived; BBS was not sent.",
                  file=sys.stderr)
        else:
            print("\nBBS was sent, but no de CALL> FBB prompt arrived before timeout.",
                  file=sys.stderr)
        if self.connected:
            try:
                self.send(make_frame(self.remote_call, self.local_call, 0x53, command=True),
                          "DISC (clean shutdown after timeout)")
            except OSError:
                pass
        return 1


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--host", default="199.231.184.112",
                        help="WordPress AX/IP public address or hostname")
    parser.add_argument("--port", type=int, default=10093,
                        help="WordPress AX/IP UDP listener port (default: 10093)")
    parser.add_argument("--bind", default="0.0.0.0",
                        help="local bind address (default: 0.0.0.0)")
    parser.add_argument("--source-port", type=int, default=0,
                        help="local UDP port; 0 selects an ephemeral port (default)")
    parser.add_argument("--source-call", default="KO4YAW-15",
                        help="AX.25 source/MAP callsign (default: KO4YAW-15)")
    parser.add_argument("--destination", default="KO4YAW-7",
                        help="WordPress AX.25 destination (default: KO4YAW-7)")
    parser.add_argument("--timeout", type=float, default=30.0,
                        help="seconds to wait for the FBB prompt (default: 30)")
    args = parser.parse_args()
    if not 1 <= args.port <= 65535 or not 0 <= args.source_port <= 65535:
        parser.error("UDP ports must be between 1 and 65535 (source may be 0)")
    if args.timeout <= 0:
        parser.error("--timeout must be greater than zero")
    probe = Probe(args)
    try:
        return probe.run()
    except KeyboardInterrupt:
        print("\nInterrupted.", file=sys.stderr)
        return 130
    finally:
        probe.sock.close()


if __name__ == "__main__":
    raise SystemExit(main())
