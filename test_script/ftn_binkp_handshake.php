#!/usr/bin/env php
<?php
/**
 * BinkP caller-side handshake probe for an FTN node.
 *
 * Usage:
 *   php ftn_binkp_handshake.php 1:2/3
 *   php ftn_binkp_handshake.php 1:2/3 --from=1:999/999
 *   php ftn_binkp_handshake.php 1:2/3 --host=mailer.example.net --port=24554
 *
 * Set FTN_SESSION_PASSWORD in the environment for an authenticated call.
 * This probe stops after M_OK; it does not exchange packet files.
 */

declare(strict_types=1);

const NODELIST_LATEST_URL = 'https://nodelist.5001.ru/download/latest?domain=fidonet';
const DEFAULT_BINKP_PORT = 24554;
const MAX_DOWNLOAD_BYTES = 20 * 1024 * 1024;
const MAX_FRAME_BYTES = 32767;
const COMMAND_FRAME_BIT = 0x8000;
const BINKP_M_NUL = 0;
const BINKP_M_ADR = 1;
const BINKP_M_PWD = 2;
const BINKP_M_OK = 4;
const BINKP_M_ERR = 5;
const BINKP_M_BSY = 6;

function fail(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Error: {$message}\n");
    exit($exitCode);
}

function usage(): void
{
    $text = <<<'TXT'
Usage:
  php ftn_binkp_handshake.php <remote-ftn-address> [options]

Options:
  --from=<address>       Local AKA (default: 1:999/999@fidonet)
  --host=<hostname>      Override endpoint from the nodelist
  --port=<number>        Override endpoint port (default: 24554)
  --timeout=<seconds>    Connect/read timeout (default: 15)
  --allow-plaintext      Permit a reusable password if peer lacks CRAM
  --help                 Show this help

Authentication:
  Set FTN_SESSION_PASSWORD in the environment. Without it, the probe sends
  the BinkP no-password marker "-". It never prints the password.

TXT;
    fwrite(STDOUT, $text);
}

function parseAddress(string $text): ?array
{
    if (!preg_match('/^(\d+):(\d+)\/(\d+)(?:\.(\d+))?(?:@([A-Za-z0-9._-]+))?$/', trim($text), $m)) {
        return null;
    }
    return [
        'zone' => (int) $m[1],
        'net' => (int) $m[2],
        'node' => (int) $m[3],
        'point' => isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0,
        'domain' => isset($m[5]) && $m[5] !== '' ? strtolower($m[5]) : 'fidonet',
    ];
}

function formatAddress(array $address): string
{
    $point = $address['point'] !== 0 ? '.' . $address['point'] : '';
    return $address['zone'] . ':' . $address['net'] . '/' . $address['node'] . $point . '@' . $address['domain'];
}

function addressesMatch(array $expected, string $candidate): bool
{
    $actual = parseAddress($candidate);
    if ($actual === null) {
        return false;
    }
    if ($expected['zone'] !== $actual['zone'] || $expected['net'] !== $actual['net'] ||
        $expected['node'] !== $actual['node'] || $expected['point'] !== $actual['point']) {
        return false;
    }
    // A reply may omit the domain. If it supplies one, require it to match.
    return $actual['domain'] === 'fidonet' || $actual['domain'] === $expected['domain'];
}

function fetchUrl(string $url): string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            fail('Could not initialize cURL.');
        }
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_USERAGENT => 'WordPress-FTN-BinkP-PoC/0.1',
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > MAX_DOWNLOAD_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($ok === false) {
            fail('Nodelist download failed: ' . ($error !== '' ? $error : 'cURL error'));
        }
        if ($status < 200 || $status >= 300) {
            fail("Nodelist server returned HTTP {$status}.");
        }
        if ($body === '') {
            fail('Nodelist download was empty.');
        }
        return $body;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 90,
            'follow_location' => 1,
            'max_redirects' => 5,
            'ignore_errors' => true,
            'header' => "User-Agent: WordPress-FTN-BinkP-PoC/0.1\r\nAccept-Encoding: gzip\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $context, 0, MAX_DOWNLOAD_BYTES + 1);
    if ($body === false) {
        fail('Nodelist download failed. Enable PHP cURL or check HTTPS access.');
    }
    if (strlen($body) > MAX_DOWNLOAD_BYTES) {
        fail('Nodelist response exceeded the 20 MiB limit.');
    }
    if (isset($http_response_header) && $http_response_header !== [] &&
        preg_match('/^HTTP\/\S+\s+(\d{3})/', end($http_response_header), $m)) {
        $status = (int) $m[1];
        if ($status < 200 || $status >= 300) {
            fail("Nodelist server returned HTTP {$status}.");
        }
    }
    if (strncmp($body, "\x1f\x8b", 2) === 0) {
        $decoded = @gzdecode($body, MAX_DOWNLOAD_BYTES);
        if ($decoded === false) {
            fail('Nodelist gzip data was invalid.');
        }
        $body = $decoded;
    }
    if ($body === '') {
        fail('Nodelist download was empty.');
    }
    return $body;
}

function unpackNodelist(string $bytes): string
{
    if (strncmp($bytes, "\x1f\x8b", 2) === 0) {
        $decoded = @gzdecode($bytes, MAX_DOWNLOAD_BYTES);
        if ($decoded === false) {
            fail('Nodelist gzip data was invalid.');
        }
        return $decoded;
    }
    if (strncmp($bytes, "PK\x03\x04", 4) === 0 || strncmp($bytes, "PK\x05\x06", 4) === 0) {
        if (!class_exists(ZipArchive::class)) {
            fail('The nodelist is ZIP-compressed; install/enable the PHP zip extension.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'ftn-nl-');
        if ($tmp === false) {
            fail('Could not create a temporary file for the nodelist archive.');
        }
        try {
            if (file_put_contents($tmp, $bytes) === false) {
                fail('Could not save the temporary nodelist archive.');
            }
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                fail('Could not open the downloaded nodelist ZIP archive.');
            }
            $text = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name !== false && preg_match('~(?:^|/)NODELIST\.\d{3}$~i', $name)) {
                    $text = $zip->getFromIndex($i);
                    break;
                }
            }
            $zip->close();
            if (!is_string($text) || $text === '') {
                fail('No NODELIST.### text file was found inside the archive.');
            }
            return $text;
        } finally {
            @unlink($tmp);
        }
    }
    return $bytes;
}

function parseNodelistEntry(string $nodelist, array $wanted): ?array
{
    $zone = null;
    $net = null;
    foreach (preg_split('/\r\n|\n|\r/', $nodelist) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === ';') {
            continue;
        }
        $fields = str_getcsv($line, ',', '"', '\\');
        if (count($fields) < 6 || !ctype_digit(trim((string) ($fields[1] ?? '')))) {
            continue;
        }
        $keyword = trim((string) ($fields[0] ?? ''));
        $number = (int) trim((string) $fields[1]);
        if (strcasecmp($keyword, 'Zone') === 0) {
            $zone = $number;
            $net = $number;
            continue;
        }
        if (strcasecmp($keyword, 'Region') === 0 || strcasecmp($keyword, 'Host') === 0) {
            $net = $number;
            continue;
        }
        if ($zone !== $wanted['zone'] || $net !== $wanted['net'] || $number !== $wanted['node']) {
            continue;
        }
        $flags = [];
        foreach (array_slice($fields, 7) as $flag) {
            $flag = trim((string) $flag);
            if ($flag !== '') {
                $flags[] = $flag;
            }
        }
        return [
            'keyword' => $keyword,
            'name' => trim((string) ($fields[2] ?? '')),
            'location' => trim((string) ($fields[3] ?? '')),
            'sysop' => trim((string) ($fields[4] ?? '')),
            'flags' => $flags,
        ];
    }
    return null;
}

function endpointFromNodelist(array $entry): array
{
    $hasBinkp = false;
    $host = null;
    $port = DEFAULT_BINKP_PORT;
    $inaHost = null;
    $inaPort = null;

    foreach ($entry['flags'] as $flag) {
        if (preg_match('/^IBN(?:\:(.*))?$/i', $flag, $m)) {
            $hasBinkp = true;
            $value = isset($m[1]) ? trim($m[1]) : '';
            if ($value !== '') {
                if (ctype_digit($value)) {
                    $port = (int) $value;
                } else {
                    [$host, $inlinePort] = splitHostPort($value, $port);
                    if ($inlinePort !== null) {
                        $port = $inlinePort;
                    }
                }
            }
        } elseif (preg_match('/^INA\:(.+)$/i', $flag, $m) && $inaHost === null) {
            [$inaHost, $inaPort] = splitHostPort(trim($m[1]), null);
        }
    }

    if (!$hasBinkp) {
        fail('The nodelist entry does not advertise BinkP (IBN).');
    }
    if ($host === null) {
        $host = $inaHost;
        if ($inaPort !== null) {
            $port = $inaPort;
        }
    }
    if ($host === null || $host === '') {
        fail('The nodelist entry has no usable INA/IBN Internet hostname. Supply --host=... to override.');
    }
    if ($port < 1 || $port > 65535) {
        fail('Nodelist entry contains an invalid BinkP port.');
    }
    return [$host, $port];
}

function splitHostPort(string $value, ?int $defaultPort): array
{
    $value = trim($value);
    if (preg_match('/^\[(.+)\](?:\:(\d+))?$/', $value, $m)) {
        return [$m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : $defaultPort];
    }
    if (preg_match('/^([^:]+):(\d+)$/', $value, $m)) {
        return [$m[1], (int) $m[2]];
    }
    return [$value, $defaultPort];
}

function writeAll($stream, string $data): void
{
    $offset = 0;
    $length = strlen($data);
    while ($offset < $length) {
        $written = @fwrite($stream, substr($data, $offset));
        if ($written === false || $written === 0) {
            fail('Socket write failed or timed out.');
        }
        $offset += $written;
    }
}

function sendCommand($stream, int $command, string $argument = ''): void
{
    $payload = chr($command) . $argument;
    $length = strlen($payload);
    if ($length < 1 || $length > MAX_FRAME_BYTES) {
        fail('Attempted to send a BinkP command frame with an invalid length.');
    }
    writeAll($stream, pack('n', COMMAND_FRAME_BIT | $length) . $payload);
}

function readExact($stream, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $chunk = @fread($stream, $length - strlen($result));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($stream);
            if (!empty($meta['timed_out'])) {
                fail('BinkP handshake timed out while waiting for a frame.');
            }
            if (feof($stream)) {
                fail('Remote system closed the connection during the handshake.');
            }
            continue;
        }
        $result .= $chunk;
    }
    return $result;
}

function readFrame($stream): array
{
    $header = readExact($stream, 2);
    $word = unpack('nvalue', $header)['value'];
    $isCommand = ($word & COMMAND_FRAME_BIT) !== 0;
    $length = $word & 0x7fff;
    if ($length < 1 || $length > MAX_FRAME_BYTES) {
        fail('Remote system sent an invalid BinkP frame length.');
    }
    $payload = readExact($stream, $length);
    if (!$isCommand) {
        return ['type' => 'data', 'id' => null, 'argument' => $payload];
    }
    return ['type' => 'command', 'id' => ord($payload[0]), 'argument' => substr($payload, 1)];
}

function cramOffer(string $argument): ?array
{
    foreach (preg_split('/\s+/', trim($argument)) as $token) {
        if (preg_match('/^CRAM-([A-Za-z0-9\/]+)-([0-9a-fA-F]+)$/', $token, $m)) {
            $challengeHex = $m[2];
            if ((strlen($challengeHex) % 2) !== 0 || strlen($challengeHex) < 16 || strlen($challengeHex) > 128) {
                continue;
            }
            $challenge = hex2bin($challengeHex);
            if ($challenge === false) {
                continue;
            }
            $algorithms = explode('/', strtoupper($m[1]));
            foreach ($algorithms as $algorithm) {
                if ($algorithm === 'MD5' || $algorithm === 'SHA1') {
                    return [$algorithm, $challenge];
                }
            }
        }
    }
    return null;
}

function commandName(int $id): string
{
    $names = [0 => 'M_NUL', 1 => 'M_ADR', 2 => 'M_PWD', 3 => 'M_FILE', 4 => 'M_OK', 5 => 'M_ERR', 6 => 'M_BSY'];
    return $names[$id] ?? ('COMMAND_' . $id);
}

function parseOptions(array $argv): array
{
    $options = [
        'remote' => null,
        'from' => '1:999/999@fidonet',
        'host' => null,
        'port' => null,
        'timeout' => 15,
        'allow_plaintext' => false,
        'help' => false,
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            $options['help'] = true;
        } elseif ($arg === '--allow-plaintext') {
            $options['allow_plaintext'] = true;
        } elseif (strpos($arg, '--from=') === 0) {
            $options['from'] = substr($arg, 7);
        } elseif (strpos($arg, '--host=') === 0) {
            $options['host'] = substr($arg, 7);
        } elseif (strpos($arg, '--port=') === 0) {
            $options['port'] = (int) substr($arg, 7);
        } elseif (strpos($arg, '--timeout=') === 0) {
            $options['timeout'] = (int) substr($arg, 10);
        } elseif (strpos($arg, '-') === 0) {
            fail("Unknown option: {$arg}", 2);
        } elseif ($options['remote'] === null) {
            $options['remote'] = $arg;
        } else {
            fail('Only one remote FTN address may be supplied.', 2);
        }
    }
    return $options;
}

$options = parseOptions($argv);
if ($options['help']) {
    usage();
    exit(0);
}
if ($options['remote'] === null) {
    usage();
    exit(2);
}
$remote = parseAddress($options['remote']);
$local = parseAddress($options['from']);
if ($remote === null) {
    fail('Remote address must look like 1:2/3, optionally with .point and @domain.', 2);
}
if ($local === null) {
    fail('Local --from address is invalid.', 2);
}
if ($remote['point'] !== 0 && $options['host'] === null) {
    fail('Point addresses are normally resolved through a boss node or pointlist. Use --host=... for this proof of concept.');
}
if ($options['timeout'] < 1 || $options['timeout'] > 120) {
    fail('--timeout must be between 1 and 120 seconds.', 2);
}

if ($options['host'] !== null) {
    [$host, $inlinePort] = splitHostPort($options['host'], null);
    $port = $options['port'] ?? $inlinePort ?? DEFAULT_BINKP_PORT;
} else {
    $nodelist = unpackNodelist(fetchUrl(NODELIST_LATEST_URL));
    $entry = parseNodelistEntry($nodelist, $remote);
    if ($entry === null) {
        fail('Remote address was not found in the latest FidoNet nodelist. Supply --host=... if this is an unlisted/test node.');
    }
    [$host, $port] = endpointFromNodelist($entry);
    if ($options['port'] !== null) {
        $port = $options['port'];
    }
}
if ($host === '' || $port < 1 || $port > 65535) {
    fail('The selected host or port is invalid.', 2);
}

$password = getenv('FTN_SESSION_PASSWORD');
if ($password === false || $password === '') {
    $password = '-';
}

$timeout = (int) $options['timeout'];
$errno = 0;
$errstr = '';
$stream = @stream_socket_client('tcp://' . (strpos($host, ':') !== false ? '[' . $host . ']' : $host) . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
if ($stream === false) {
    fail("Could not connect to {$host}:{$port}: {$errstr} ({$errno}).");
}
stream_set_timeout($stream, $timeout);
stream_set_blocking($stream, true);

fwrite(STDOUT, 'Connected to ' . $host . ':' . $port . "\n");
fwrite(STDOUT, 'Local AKA: ' . formatAddress($local) . "\n");
fwrite(STDOUT, 'Expected remote: ' . formatAddress($remote) . "\n");

// BinkP/1.0 caller identification preamble. These M_NUL frames are optional.
sendCommand($stream, BINKP_M_NUL, 'SYS WordPress FTN proof of concept');
sendCommand($stream, BINKP_M_NUL, 'ZYZ WordPress FTN PoC');
sendCommand($stream, BINKP_M_NUL, 'LOC Unknown');
sendCommand($stream, BINKP_M_NUL, 'VER WordPress-FTN-PoC/0.1 binkp/1.0');
sendCommand($stream, BINKP_M_NUL, 'TIME ' . gmdate('Y-m-d H:i:s') . ' +0000');
sendCommand($stream, BINKP_M_ADR, formatAddress($local));

$remoteAddresses = [];
$cram = null;
$remoteInfo = [];
while ($remoteAddresses === []) {
    $frame = readFrame($stream);
    if ($frame['type'] !== 'command') {
        fail('Received a data frame during BinkP handshake; closing.');
    }
    $id = $frame['id'];
    $argument = $frame['argument'];
    if ($id === BINKP_M_NUL) {
        $remoteInfo[] = $argument;
        $offer = cramOffer($argument);
        if ($offer !== null) {
            $cram = $offer;
        }
        continue;
    }
    if ($id === BINKP_M_ADR) {
        $remoteAddresses = preg_split('/\s+/', trim($argument), -1, PREG_SPLIT_NO_EMPTY);
        if ($remoteAddresses === []) {
            fail('Remote sent an empty M_ADR address list.');
        }
        continue;
    }
    if ($id === BINKP_M_ERR || $id === BINKP_M_BSY) {
        fail(commandName($id) . ': ' . $argument);
    }
    // Unknown BinkP commands are ignored for forward compatibility.
}

$matched = false;
foreach ($remoteAddresses as $candidate) {
    if (addressesMatch($remote, $candidate)) {
        $matched = true;
        break;
    }
}
if (!$matched) {
    sendCommand($stream, BINKP_M_ERR, 'Remote address does not match the requested FTN node');
    fclose($stream);
    fail('Remote did not announce the requested FTN address. No password was sent.');
}
fwrite(STDOUT, 'Remote announced the requested FTN address.');
if ($remoteInfo !== []) {
    fwrite(STDOUT, ' Remote preamble: ' . implode(' | ', $remoteInfo));
}
fwrite(STDOUT, "\n");

if ($password !== '-' && $cram !== null) {
    [$algorithm, $challenge] = $cram;
    $digest = hash_hmac(strtolower($algorithm), $challenge, $password);
    sendCommand($stream, BINKP_M_PWD, 'CRAM-' . $algorithm . '-' . $digest);
    fwrite(STDOUT, 'Sent CRAM-' . $algorithm . ' challenge response.\n');
} else {
    if ($password !== '-' && !$options['allow_plaintext']) {
        sendCommand($stream, BINKP_M_ERR, 'CRAM authentication required by this probe');
        fclose($stream);
        fail('Peer did not offer CRAM-MD5/SHA1. Refusing to send a reusable password in plaintext. Use --allow-plaintext only for a trusted test link.');
    }
    sendCommand($stream, BINKP_M_PWD, $password);
    fwrite(STDOUT, ($password === '-' ? 'Sent the no-password marker.' : 'Sent a plaintext session password as explicitly allowed.') . PHP_EOL);
}

while (true) {
    $frame = readFrame($stream);
    if ($frame['type'] !== 'command') {
        fail('Received a data frame before handshake completion; closing.');
    }
    if ($frame['id'] === BINKP_M_NUL || $frame['id'] === BINKP_M_ADR) {
        continue;
    }
    if ($frame['id'] === BINKP_M_OK) {
        fwrite(STDOUT, 'BinkP handshake succeeded: remote returned M_OK ' . $frame['argument'] . "\n");
        fwrite(STDOUT, "Handshake probe complete; no packet files were exchanged.\n");
        fclose($stream);
        exit(0);
    }
    if ($frame['id'] === BINKP_M_ERR || $frame['id'] === BINKP_M_BSY) {
        fclose($stream);
        fail(commandName($frame['id']) . ': ' . $frame['argument']);
    }
    fail('Unexpected ' . commandName($frame['id']) . ' during handshake.');
}
