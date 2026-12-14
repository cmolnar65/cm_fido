"""Move IPv4 datagrams between a preconfigured Linux TUN and the AX/IP worker."""
import fcntl
import os
import selectors
import socket
import struct
import sys

TUNSETIFF = 0x400454CA
IFF_TUN = 0x0001
IFF_NO_PI = 0x1000
MAX_PACKET = 256


def run():
    parent = os.getppid()
    socket.if_nametoindex("cmfidoip")
    with socket.socket(fileno=3) as channel, open("/dev/net/tun", "r+b", buffering=0) as tun:
        request = bytearray(40)
        struct.pack_into("16sH", request, 0, b"cmfidoip", IFF_TUN | IFF_NO_PI)
        fcntl.ioctl(tun, TUNSETIFF, request)
        channel.setblocking(False)
        os.set_blocking(tun.fileno(), False)
        channel.send(b"ready")
        with selectors.DefaultSelector() as ready:
            ready.register(channel, selectors.EVENT_READ)
            ready.register(tun, selectors.EVENT_READ)
            while parent > 1 and os.getppid() == parent:
                for key, _ in ready.select(timeout=1):
                    try:
                        if key.fileobj is channel:
                            packet = channel.recv(MAX_PACKET + 1)
                            if not packet:
                                return
                            if len(packet) <= MAX_PACKET:
                                tun.write(packet)
                        else:
                            packet = tun.read(MAX_PACKET + 1)
                            if packet and len(packet) <= MAX_PACKET:
                                channel.send(packet)
                    except BlockingIOError:
                        continue


if __name__ == "__main__":
    try:
        run()
    except OSError as error:
        print(f"CM-Fido IPv4 TUN: {error}", file=sys.stderr)
        sys.exit(1)
