#!/usr/bin/env python3
"""Capture one scheduled KO4YAW-15 reverse poll using the shared recorder."""
import subprocess
import sys

from capture_packet_reverse_poll import main


if __name__ == "__main__":
    try:
        main(default_peer="KO4YAW-15")
    except (OSError, RuntimeError, ValueError, subprocess.SubprocessError) as error:
        sys.exit(f"Capture failed: {error}")
