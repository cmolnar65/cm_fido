"""Run from repository root with CM_FIDO_TEST_WP_ROOT set to disposable WordPress."""
import json
import os
import pathlib
import signal
import socket
import subprocess
import tempfile
import time


def address(name, end=False):
    return bytes(ord(i) << 1 for i in name.ljust(6)) + bytes([96 + int(end)])


def packet(channel, text):
    path = address("TEST") + address("K1ABC") + address("KO4YAW", True)
    return bytes([192, channel << 4]) + path + b"\x03\xf0" + text + b"\xc0"


def wait_status(root, condition):
    deadline = time.monotonic() + 6
    rows = {}
    while time.monotonic() < deadline:
        path = root / "status.json"
        if path.exists():
            data = json.loads(path.read_text())
            rows = {row["port"]: row for row in data["ports"]}
            if condition(rows):
                return rows
        time.sleep(0.05)
    raise AssertionError(rows)


# Keep the modem, settings and state directory local to this process.
FIXTURE = """<?php
define('CM_FIDO_KISS_STATE_DIR',dirname(__DIR__));
require getenv('CM_FIDO_TEST_WP_ROOT').'/wp-load.php';
add_filter('pre_option_'.CM_FIDO_Settings::OPTION_NAME,static fn()=>['enable_packet_mail'=>1]);
add_filter('pre_option_'.CM_FIDO_Packet_Mail_Settings::OPTION_NAME,static fn()=>['nodecall'=>'KO4YAW','beacon_mail_interval'=>0]);
add_filter('pre_option_'.CM_FIDO_KISS_Port_Settings::OPTION_NAME,static function(){
 $card=['driver'=>'kiss','host'=>'127.0.0.1','tcpport'=>(int)getenv('TESTPORT'),'id'=>'LAB','enabled'=>1,'paclen'=>80,'frack'=>10000,'resptime'=>3000,'retries'=>5,'maxframe'=>6,'digiflag'=>1,'enable_digipeating'=>1,'digiport'=>0];
 return [7=>['portnum'=>7,'channel'=>0,'listen_only'=>is_file(__DIR__.'/listen')]+$card,8=>['portnum'=>8,'channel'=>1,'listen_only'=>1]+$card];
});
add_filter('pre_update_option_cm_fido_packet_forwarding_status_port_7',static fn($value,$old)=>$old,10,2);
add_filter('query',static function($sql){
 global $wpdb;
 if(!str_starts_with($sql,'SELECT option_name,option_value FROM '))return $sql;
 $rows=[];
 foreach([CM_FIDO_Settings::OPTION_NAME,CM_FIDO_KISS_Port_Settings::OPTION_NAME,CM_FIDO_Packet_Mail_Settings::OPTION_NAME,CM_FIDO_APRS::OPTION_NAME] as $key) {
   if($key===CM_FIDO_KISS_Port_Settings::OPTION_NAME && is_file(__DIR__.'/missing'))continue;
   $rows[]=$wpdb->prepare('SELECT %s AS option_name,%s AS option_value',$key,serialize(get_option($key,[])));
 }
 return implode(' UNION ALL ',$rows);
});
"""


def run(root, server):
    wp = root / "wp"
    wp.mkdir()
    (wp / "wp-load.php").write_text(FIXTURE)
    server.bind(("127.0.0.1", 0))
    server.listen()
    server.settimeout(8)
    env = dict(os.environ, WP_ROOT=str(wp), TESTPORT=str(server.getsockname()[1]))
    worker = subprocess.Popen(["php", "worker/cm-fido-kiss-worker.php"],
                              env=env, stderr=subprocess.PIPE)
    try:
        conn, _ = server.accept()
        with conn:
            conn.settimeout(3)
            conn.sendall(packet(1, b"RXONLY") * 200 + packet(0, b"BEFORE"))
            reply = b""
            while not reply.endswith(b"BEFORE\xc0"):
                part = conn.recv(4096)
                assert part and len(reply) < 4096
                reply += part
            assert b"RXONLY" not in reply
            rows = wait_status(root, lambda r: r[8]["received_frames"] == 200
                               and r[7]["written_frames"] == 1)
            assert rows[8]["written_frames"] == 0
            print("PASS 200 receive-only frames and one complete write on sibling channel")
            (wp / "listen").touch()
            wait_status(root, lambda r: r[7]["listen_only"])
            conn.sendall(packet(0, b"AFTER"))
            rows = wait_status(root, lambda r: r[7]["received_frames"] == 2)
            assert rows[7]["digipeated_frames"] == 1
            conn.settimeout(0.45)
            try:
                raise AssertionError(conn.recv(4096))
            except socket.timeout:
                print("PASS no TX after listen-only")
            (wp / "missing").touch()
            conn.settimeout(4)
            assert conn.recv(4096) == b""
            print("PASS missing port option suppresses modem")
        (wp / "missing").unlink()
        conn, _ = server.accept()
        with conn:
            conn.sendall(packet(0, b"RECONNECT"))
            rows = wait_status(root, lambda r: r[7]["received_frames"] == 3)
            assert rows[7]["listen_only"] and rows[7]["queued_frames"] == 1
            print("PASS reconnect retains listen-only restriction")
    finally:
        if worker.poll() is None:
            worker.send_signal(signal.SIGTERM)
        try:
            _, log = worker.communicate(timeout=5)
        except subprocess.TimeoutExpired:
            worker.kill()
            worker.wait()
            raise
        assert worker.returncode == 0 and b"Fatal error" not in log, log


if __name__ == "__main__":
    if not os.environ.get("CM_FIDO_TEST_WP_ROOT"):
        raise SystemExit("Set CM_FIDO_TEST_WP_ROOT to disposable WordPress.")
    with tempfile.TemporaryDirectory() as directory, socket.socket() as listener:
        run(pathlib.Path(directory), listener)
