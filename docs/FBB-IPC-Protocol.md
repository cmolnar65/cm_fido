# FBB IPC framing contract

This document describes the first building block for FBB process isolation. The
codec is not wired into the AX/IP worker: existing FBB forwarding, spool
handling, and packet operation are unchanged. It does not start or supervise a
child process.

## Channel and frame

One codec instance represents one direction pair for one peer and one
process-session identity. Each peer/session requires its own instances in the
parent and child. A supervisor must issue a fresh, lowercase 32-hex-character
session ID whenever it replaces a child. The ID correlates messages; it is not
authentication.

Frames are canonical JSON objects terminated by a single newline. The encoder
produces the following fields:

| Field | Meaning |
| --- | --- |
| `v` | Protocol version, currently integer `1`. |
| `peer` | Uppercase AX.25 peer callsign for this channel. |
| `session` | The channel's 32-character lowercase hexadecimal session ID. |
| `seq` | Per-direction integer sequence, starting at 1. |
| `type` | Lowercase event name: a letter followed by up to 47 lowercase letters, digits, or underscores. |
| `payload` | Canonical base64 encoding of the event's binary payload. |

The parser checks all six fields, identity, canonical JSON and base64, and
the next exact sequence. It rejects missing or extra fields, duplicate JSON
keys, stale sessions, other peers, duplicates, and out-of-order messages. A received
protocol error closes that codec instance. A separate peer's codec is
unaffected.

The framing codec deliberately does not assign application meanings to event
names. The future FBB integration must define an allowlist and validate each
event's contents and state before acting on it. Session IDs are not a
substitute for private local-socket permissions or process ownership.

## Bounds and stream handling

- A decoded event payload is limited to **65,536 bytes**.
- A JSON frame is limited to **90,000 bytes**, excluding the newline.
- Buffered input is limited to **262,144 bytes**.
- Sequence numbers stop at **2,147,483,647** rather than wrapping.

FBB transfers can exceed one IPC event. A future application layer must split
large data into bounded events and define its own reassembly and durable
acknowledgment rules. This framing step does not change existing FBB message
size limits.

`encode()` returns bytes for one complete frame. It does not write a stream,
queue output, or handle short writes. The supervisor must retain unsent bytes,
enforce a bounded output queue, and apply backpressure.

The stream reader calls `append()` with available bytes, then repeatedly
calls `next()` to consume complete events. `next()` returns one event or
`null` if more bytes are needed. After EOF, the caller must first drain
complete events and then call `finishInput()`; unconsumed or truncated bytes
cause a protocol error. Input cannot resume after EOF, although the other
stream direction may remain open.

Read in bounded chunks and drain events before the input buffer limit is
reached. Oversized or malformed input fails the channel; it must not be
silently truncated. Do not put IPC payload contents in worker logs.

## Durability and later work

The codec does not acknowledge AX.25 frames, commit FBB messages, remove spool
files, or provide exactly-once processing. A successful frame decode means only
that a local event was framed correctly.

The later integration must define which process owns each staged frame, what
constitutes durable acceptance, and when the parent may retire a spool record.
If a process or channel fails before the required acknowledgment, the work
must remain recoverable under the existing spool and BID rules. Process
supervision, actual FBB isolation, fallback behavior, and native socket tests
are subsequent steps in the
[AX/IP persistence and isolation plan](AXIP-Persistence-and-Isolation.md).
