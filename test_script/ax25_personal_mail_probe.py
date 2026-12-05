#!/usr/bin/env python3
"""Send one test Personal message to the cm_fido FBB receiver via LinBPQ.

Run on KO4YAW-15, using the BPQ Telnet Server's configured TCP port:
    python3 ax25_personal_mail_probe.py --port <BPQ-Telnet-port>

The script logs into the LinBPQ Telnet Server, issues "C 1 KO4YAW-7", enters
"BBS" only after the AX.25 link reports connected, waits for the cm_fido B2F
greeting and "de KO4YAW>" prompt, then sends one uncompressed FBB (FB) P
proposal and binary record sequence. No third-party Python modules are used.
"""

from __future__ import annotations

import argparse
import getpass
import re
import secrets
import select
import socket
import sys
import time
from typing import Optional, Pattern, Tuple


IAC = 255
DONT = 254
DO = 253
WONT = 252
WILL = 251
SB = 250
SE = 240
TELNET_ECHO = 1
TELNET_SUPPRESS_GO_AHEAD = 3


class TelnetStream:
    """Small Telnet codec: handle option negotiation and preserve data bytes."""

    def __init__(self, sock: socket.socket) -> None:
        self.sock = sock
        self.rx = bytearray()
        self._state = 0
        self._command = 0
        self._remote_options = set()
        self._local_options = set()
        self._refused_remote_options = set()
        self._refused_local_options = set()

    def _send_raw(self, data: bytes) -> None:
        self.sock.sendall(data)

    @staticmethod
    def telnet_encode(data: bytes) -> bytes:
        # Telnet reserves IAC (0xff); encode a literal data byte as IAC IAC.
        return data.replace(bytes((IAC,)), bytes((IAC, IAC)))

    def send_data(self, data: bytes) -> None:
        self._send_raw(self.telnet_encode(data))

    def send_line(self, line: str) -> None:
        self.send_data(line.encode("ascii") + b"\r")

    def _negotiate(self, command: int, option: int) -> None:
        supported = option in (TELNET_ECHO, TELNET_SUPPRESS_GO_AHEAD)
        if command == WILL:
            if supported and option not in self._remote_options:
                self._remote_options.add(option)
                self._send_raw(bytes((IAC, DO, option)))
            elif not supported and option not in self._refused_remote_options:
                self._refused_remote_options.add(option)
                self._send_raw(bytes((IAC, DONT, option)))
        elif command == DO:
            if supported and option not in self._local_options:
                self._local_options.add(option)
                self._send_raw(bytes((IAC, WILL, option)))
            elif not supported and option not in self._refused_local_options:
                self._refused_local_options.add(option)
                self._send_raw(bytes((IAC, WONT, option)))
        elif command == WONT:
            self._remote_options.discard(option)
        elif command == DONT:
            self._local_options.discard(option)

    def _decode(self, data: bytes) -> bytes:
        output = bytearray()
        for byte in data:
            if self._state == 0:
                if byte == IAC:
                    self._state = 1
                else:
                    output.append(byte)
            elif self._state == 1:
                if byte == IAC:
                    output.append(IAC)
                    self._state = 0
                elif byte in (WILL, WONT, DO, DONT):
                    self._command = byte
                    self._state = 2
                elif byte == SB:
                    self._state = 3
                else:
                    self._state = 0
            elif self._state == 2:
                self._negotiate(self._command, byte)
                self._state = 0
            elif self._state == 3:
                if byte == IAC:
                    self._state = 4
            elif self._state == 4:
                self._state = 0 if byte == SE else 3
        return bytes(output)

    def read_until(self, pattern: Pattern[bytes], timeout: float, description: str) -> bytes:
        deadline = time.monotonic() + timeout
        while True:
            match = pattern.search(bytes(self.rx))
            if match:
                result = bytes(self.rx)
                self.rx.clear()
                return result

            remaining = deadline - time.monotonic()
            if remaining <= 0:
                transcript = bytes(self.rx).decode("latin-1", "replace")
                raise TimeoutError(
                    f"Timed out waiting for {description}. Last received data:\n"
                    f"{transcript[-1200:] or '(no printable data)'}"
                )
            readable, _, _ = select.select([self.sock], [], [], remaining)
            if not readable:
                continue
            try:
                chunk = self.sock.recv(4096)
            except OSError as error:
                received = bytes(self.rx).decode("latin-1", "replace")
                raise ConnectionError(
                    f"Socket closed while waiting for {description}: {error}. "
                    f"Decoded server data so far: {received[-1200:] or '(none)'}"
                ) from error
            if not chunk:
                raise ConnectionError(f"Connection closed while waiting for {description}.")
            self.rx.extend(self._decode(chunk))

    def close(self) -> None:
        try:
            self.sock.shutdown(socket.SHUT_RDWR)
        except OSError:
            pass
        self.sock.close()


def make_fbb_records(subject: str, body: str) -> Tuple[bytes, bytes]:
    message = (subject + "\r\n" + body.rstrip("\r\n") + "\r\n").encode("ascii")
    header = subject.encode("ascii") + b"\0" + b"000000" + b"\0"
    if len(header) > 255:
        raise ValueError("FBB title/header is too long.")

    records = bytearray((1, len(header)))
    records.extend(header)
    checksum = sum(message) & 0xFF
    for offset in range(0, len(message), 250):
        block = message[offset : offset + 250]
        records.extend((2, len(block)))
        records.extend(block)
    records.extend((4, (-checksum) & 0xFF))
    return bytes(records), message


def proposal_checksum(line: bytes) -> int:
    # FBB F> carries the additive complement of proposal lines including CR.
    return (-sum(line + b"\r")) & 0xFF


def clean_line(data: bytes) -> str:
    return data.decode("latin-1", "replace").replace("\r", "").strip()


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--host", default="127.0.0.1", help="BPQ Telnet Server host (default: 127.0.0.1)")
    parser.add_argument("--port", required=True, type=int, help="BPQ Telnet Server TCP port from bpq32.cfg")
    parser.add_argument("--login-user", default="cmolnar", help="LinBPQ Telnet Server username (default: cmolnar)")
    parser.add_argument("--from-call", default="KO4YAW", help="FBB sender base callsign (default: KO4YAW)")
    parser.add_argument("--to", default="KO4YAW", help="Packet user callsign receiving the test message")
    parser.add_argument("--timeout", default=35, type=float, help="Seconds to wait at each protocol step (default: 35)")
    parser.add_argument("--body", default="Synthetic FBB Personal-message test from KO4YAW-15. No reply is needed.",
                        help="Test body; keep it plain ASCII")
    args = parser.parse_args()
    stage = "connecting to the BPQ Telnet Server"

    if not 1 <= args.port <= 65535:
        parser.error("--port must be between 1 and 65535")
    if not re.fullmatch(r"[A-Za-z0-9/-]{1,6}", args.to):
        parser.error("--to must be a base callsign of at most six letters/digits (no SSID)")
    if not args.body.isascii():
        parser.error("--body must contain ASCII characters only")

    bid = "KY" + f"{secrets.randbelow(10**10):010d}"
    subject = "FBB test " + bid
    source_call = args.from_call.upper()
    if not re.fullmatch(r"[A-Z0-9/]{1,6}", source_call):
        parser.error("--from-call must be a base callsign of at most six characters, without an SSID")
    proposal = f"FB P {source_call} - {args.to.upper()} {bid} "
    records, message = make_fbb_records(subject, args.body)
    proposal_line = (proposal + str(len(message))).encode("ascii")
    checksum = proposal_checksum(proposal_line)

    print("This will send one private FBB test message:")
    print(f"  From: {source_call} (LinBPQ Telnet user: {args.login_user})")
    print(f"  To:   {args.to.upper()}")
    print(f"  BID:  {bid}")
    print(f"  Subject: {subject}")
    print(f"  Bytes: {len(message)}")
    if input("Type SEND to connect and transmit this message: ").strip() != "SEND":
        print("Cancelled; no connection was made and no message was sent.")
        return 2

    stream: Optional[TelnetStream] = None
    try:
        sock = socket.create_connection((args.host, args.port), timeout=15)
        sock.settimeout(args.timeout)
        stream = TelnetStream(sock)

        stage = "waiting for the LinBPQ login or command prompt"
        login_or_prompt = re.compile(rb"(?im)(user\s*:|Callsign\s*:|^[^\r\n]*\}\s*$)")
        initial = stream.read_until(login_or_prompt, args.timeout, "LinBPQ user/callsign login prompt or node prompt")
        if re.search(rb"(?i)(?:user|Callsign)\s*:", initial):
            stage = "sending LinBPQ Telnet username and waiting for password prompt"
            print(f"TX LinBPQ Telnet username: {args.login_user!r}")
            stream.send_line(args.login_user)
            stream.read_until(re.compile(rb"(?i)Password\s*:"), args.timeout, "LinBPQ Password prompt")
            password = getpass.getpass("LinBPQ Telnet password: ")
            stage = "sending LinBPQ password and waiting for command prompt"
            stream.send_line(password)
            # Avoid retaining the credential in a local variable longer than needed.
            password = ""
            stream.read_until(re.compile(rb"(?im)^[^\r\n]*\}\s*$"), args.timeout, "LinBPQ command prompt")
        elif not re.search(rb"(?m)^[^\r\n]*\}\s*$", initial):
            raise RuntimeError("The BPQ Telnet login ended without a recognizable node command prompt.")

        print("Connected to the LinBPQ command prompt.")
        stage = "sending CONNECT through Port 1 to KO4YAW-7 and waiting for link confirmation"
        connect_command = b"C 1 KO4YAW-7\r"
        print(f"TX LinBPQ command ({len(connect_command)} bytes): {connect_command!r}")
        stream.send_data(connect_command)
        connected = stream.read_until(
            re.compile(rb"(?i)(\*\*\*\s*connected[^\r\n]*|connected\s+to[^\r\n]*|link\s+connected)"),
            args.timeout,
            "Port 1 connection to KO4YAW-7",
        )
        print("AX.25 link reported connected:", clean_line(connected)[-240:])

        stage = "sending BBS and waiting for the cm_fido FBB greeting"
        bbs_command = b"BBS\r"
        print(f"TX LinBPQ command ({len(bbs_command)} bytes): {bbs_command!r}")
        stream.send_data(bbs_command)
        greeting = stream.read_until(
            re.compile(rb"(?is)\[BPQ[^\]\r\n]*-B2F\].{0,400}de\s+KO4YAW>"),
            args.timeout,
            'cm_fido B2F greeting and "de KO4YAW>" prompt',
        )
        print("cm_fido BBS prompt received:", clean_line(greeting)[-240:])

        stage = "sending the FBB Personal proposal and waiting for FS"
        proposal_wire = proposal_line + b"\r"
        checksum_wire = f"F> {checksum:02X}".encode("ascii") + b"\r"
        proposal_block = proposal_wire + checksum_wire
        print(f"TX FBB proposal block ({len(proposal_block)} bytes, exact protocol data):")
        print("  repr: " + repr(proposal_block))
        print("  hex:  " + proposal_block.hex(" "))
        stream.send_data(proposal_block)
        reply = stream.read_until(re.compile(rb"(?i)(?:^|[\r\n])FS\s*[^\r\n]*"), args.timeout, "FBB proposal response")
        reply_text = clean_line(reply)
        print("Proposal response:", reply_text[-120:])
        if not re.search(rb"(?i)(?:^|[\r\n])FS\s*\+", reply):
            raise RuntimeError("The receiver did not accept the Personal-message proposal; no message body was sent.")

        # BPQ Telnet forwards connected-mode input through its CR-delimited
        # terminal path. A final CR flushes the trailing binary EOT/checksum
        # bytes after the message's own CRLF. The receiver ignores this empty
        # post-transfer line.
        stage = "sending FBB binary records and waiting for receiver completion"
        binary_stream = records + b"\r"
        telnet_wire = TelnetStream.telnet_encode(binary_stream)
        print(f"TX FBB binary record stream ({len(binary_stream)} bytes before Telnet escaping):")
        print("  hex: " + binary_stream.hex(" "))
        print(f"  repr: {binary_stream!r}")
        print(f"Telnet TCP data bytes ({len(telnet_wire)} bytes):")
        print("  hex: " + telnet_wire.hex(" "))
        stream.send_data(binary_stream)
        print("FBB message records sent; waiting for receiver completion.")
        completion = stream.read_until(
            re.compile(rb"(?i)(?:^|[\r\n])(FF|FQ)(?:[ \t\r\n]|$)"),
            args.timeout,
            "receiver FBB completion (FF) or rejection/quit (FQ)",
        )
        completion_text = clean_line(completion)
        print("Receiver response:", completion_text[-120:])
        if not re.search(rb"(?i)(?:^|[\r\n])FF(?:[ \t\r\n]|$)", completion):
            raise RuntimeError("The receiver did not confirm a completed transfer; check its AX/IP/FBB logs.")

        # FQ closes the FBB exchange after the receiver's FF confirmation.
        stage = "sending FQ to close the FBB exchange"
        quit_line = b"FQ\r"
        print(f"TX FBB close ({len(quit_line)} bytes): {quit_line!r}")
        stream.send_data(quit_line)
        print(f"Sent FQ. Test message BID {bid} was accepted by the receiver for durable toss/defer handling.")
        return 0
    except (OSError, TimeoutError, ConnectionError, RuntimeError, ValueError) as error:
        print(f"Probe failed during {stage}: {error}", file=sys.stderr)
        return 1
    finally:
        if stream is not None:
            stream.close()


if __name__ == "__main__":
    raise SystemExit(main())
