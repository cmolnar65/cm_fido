#!/usr/bin/env python3
"""Send one test Personal message to the cm_fido FBB receiver via LinBPQ.

Run on KO4YAW-15, using the BPQ Telnet Server's configured TCP port:
    python3 ax25_personal_mail_probe.py --port <BPQ-Telnet-port>

The script uses the LinBPQ terminal login, issues "C 1 KO4YAW-7", enters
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

    def _send_raw(self, data: bytes) -> None:
        self.sock.sendall(data)

    def send_data(self, data: bytes) -> None:
        # Telnet reserves IAC (0xff); encode a literal data byte as IAC IAC.
        self._send_raw(data.replace(bytes((IAC,)), bytes((IAC, IAC))))

    def send_line(self, line: str) -> None:
        self.send_data(line.encode("ascii") + b"\r")

    def _negotiate(self, command: int, option: int) -> None:
        if command == WILL:
            response = DO if option in (TELNET_ECHO, TELNET_SUPPRESS_GO_AHEAD) else DONT
        elif command == DO:
            response = WILL if option in (TELNET_ECHO, TELNET_SUPPRESS_GO_AHEAD) else WONT
        else:
            return
        self._send_raw(bytes((IAC, response, option)))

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
            chunk = self.sock.recv(4096)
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
    parser.add_argument("--login-call", default="KO4YAW-15", help="LinBPQ Telnet login callsign")
    parser.add_argument("--to", default="KO4YAW", help="Packet user callsign receiving the test message")
    parser.add_argument("--timeout", default=35, type=float, help="Seconds to wait at each protocol step (default: 35)")
    parser.add_argument("--body", default="Synthetic FBB Personal-message test from KO4YAW-15. No reply is needed.",
                        help="Test body; keep it plain ASCII")
    args = parser.parse_args()

    if not 1 <= args.port <= 65535:
        parser.error("--port must be between 1 and 65535")
    if not re.fullmatch(r"[A-Za-z0-9/-]{1,6}", args.to):
        parser.error("--to must be a base callsign of at most six letters/digits (no SSID)")
    if not args.body.isascii():
        parser.error("--body must contain ASCII characters only")

    bid = "KY" + f"{secrets.randbelow(10**10):010d}"
    subject = "FBB test " + bid
    source_call = args.login_call.split("-", 1)[0].upper()
    if not re.fullmatch(r"[A-Z0-9/]{1,6}", source_call):
        parser.error("the source base callsign in --login-call must be at most six characters, without an SSID")
    proposal = f"FB P {source_call} - {args.to.upper()} {bid} "
    records, message = make_fbb_records(subject, args.body)
    proposal_line = (proposal + str(len(message))).encode("ascii")
    checksum = proposal_checksum(proposal_line)

    print("This will send one private FBB test message:")
    print(f"  From: {args.login_call.split('-', 1)[0].upper()} (LinBPQ login: {args.login_call.upper()})")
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

        login_or_prompt = re.compile(rb"(?im)(Callsign\s*:|^[^\r\n]*\}\s*$)")
        initial = stream.read_until(login_or_prompt, args.timeout, "LinBPQ Callsign prompt or node prompt")
        if re.search(rb"(?i)Callsign\s*:", initial):
            stream.send_line(args.login_call.upper())
            stream.read_until(re.compile(rb"(?i)Password\s*:"), args.timeout, "LinBPQ Password prompt")
            password = getpass.getpass("LinBPQ Telnet password: ")
            stream.send_line(password)
            # Avoid retaining the credential in a local variable longer than needed.
            password = ""
            stream.read_until(re.compile(rb"(?im)^[^\r\n]*\}\s*$"), args.timeout, "LinBPQ command prompt")
        elif not re.search(rb"(?m)^[^\r\n]*\}\s*$", initial):
            raise RuntimeError("The BPQ Telnet login ended without a recognizable node command prompt.")

        print("Connected to the LinBPQ command prompt.")
        stream.send_line("C 1 KO4YAW-7")
        connected = stream.read_until(
            re.compile(rb"(?i)(\*\*\*\s*connected[^\r\n]*|connected\s+to[^\r\n]*|link\s+connected)"),
            args.timeout,
            "Port 1 connection to KO4YAW-7",
        )
        print("AX.25 link reported connected:", clean_line(connected)[-240:])

        stream.send_line("BBS")
        greeting = stream.read_until(
            re.compile(rb"(?is)\[BPQ[^\]\r\n]*-B2F\].{0,400}de\s+KO4YAW>"),
            args.timeout,
            'cm_fido B2F greeting and "de KO4YAW>" prompt',
        )
        print("cm_fido BBS prompt received:", clean_line(greeting)[-240:])

        stream.send_line(proposal_line.decode("ascii"))
        stream.send_line(f"F> {checksum:02X}")
        reply = stream.read_until(re.compile(rb"(?i)(?:^|[\r\n])FS\s*[^\r\n]*"), args.timeout, "FBB proposal response")
        reply_text = clean_line(reply)
        print("Proposal response:", reply_text[-120:])
        if not re.search(rb"(?i)(?:^|[\r\n])FS\s*\+", reply):
            raise RuntimeError("The receiver did not accept the Personal-message proposal; no message body was sent.")

        # BPQ Telnet forwards connected-mode input through its CR-delimited
        # terminal path. A final CR flushes the trailing binary EOT/checksum
        # bytes after the message's own CRLF. The receiver ignores this empty
        # post-transfer line.
        stream.send_data(records + b"\r")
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
        stream.send_line("FQ")
        print(f"Sent FQ. Test message BID {bid} was accepted by the receiver for durable toss/defer handling.")
        return 0
    except (OSError, TimeoutError, ConnectionError, RuntimeError, ValueError) as error:
        print(f"Probe failed: {error}", file=sys.stderr)
        return 1
    finally:
        if stream is not None:
            stream.close()


if __name__ == "__main__":
    raise SystemExit(main())
