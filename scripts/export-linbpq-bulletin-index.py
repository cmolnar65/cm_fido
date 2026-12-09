#!/usr/bin/env python3
"""Export public article IDs from a LinBPQ 6.0.26.1 DIRMES.SYS format-2 snapshot."""
import argparse
import csv
import datetime
import re
import struct
import sys
from pathlib import Path

RECORD_SIZE = 308
GROUP = re.compile(r"[A-Za-z0-9][A-Za-z0-9._+-]{0,99}")
BID = re.compile(r"[!-~]{1,12}")


def extract(data):
    if len(data) < RECORD_SIZE or len(data) % RECORD_SIZE or data[1] != 2:
        raise ValueError("Unsupported DIRMES.SYS layout. Expected packed 308-byte format-2 records.")
    count, latest = struct.unpack_from("<ii", data, 2)
    if count != len(data) // RECORD_SIZE - 1 or latest < 0:
        raise ValueError("Header count does not match the file. Use a consistent read-only snapshot.")

    numbers = set()
    for offset in range(RECORD_SIZE, len(data), RECORD_SIZE):
        record = data[offset:offset + RECORD_SIZE]
        number = struct.unpack_from("<i", record, 2)[0]
        if number < 1 or number > latest or number in numbers:
            raise ValueError(f"Invalid or duplicate message number at offset {offset}.")
        numbers.add(number)
        if record[:1] != b"B" or record[1:2] in (b"K", b"H"):
            continue
        to = record[69:76].split(b"\0", 1)[0].decode("ascii")
        via = record[21:62].split(b"\0", 1)[0].decode("ascii")
        bid = record[76:89].split(b"\0", 1)[0].decode("ascii")
        group = f"{to}.{via}"
        if not GROUP.fullmatch(group) or not BID.fullmatch(bid):
            raise ValueError(f"Public bulletin {number} has an invalid group or BID.")
        epoch = struct.unpack_from("<q", record, 255)[0]
        date = datetime.datetime.fromtimestamp(epoch, datetime.timezone.utc).strftime("%a, %d %b %y %H:%M:%S Z") if epoch > 0 else ""
        yield group, number, bid, date


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("snapshot", type=Path)
    parser.add_argument("csv_file", type=Path, help="New output file. Existing files are preserved.")
    args = parser.parse_args()
    try:
        rows = list(extract(args.snapshot.read_bytes()))
        with args.csv_file.open("x", encoding="utf-8", newline="") as output:
            writer = csv.writer(output)
            writer.writerow(("groupname", "message_id", "bid", "date"))
            writer.writerows(rows)
    except (OSError, ValueError, OverflowError) as exc:
        parser.exit(1, f"{exc}\n")
    print(f"Exported {len(rows)} public bulletin mappings.")


if __name__ == "__main__":
    main()
