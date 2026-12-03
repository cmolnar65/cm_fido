#!/usr/bin/env php
<?php
/**
 * Download the latest FidoNet nodelist and print Zone 1 node entries
 * whose location field identifies Colorado (CO or COLORADO).
 *
 * Usage: php get_colorado_nodes.php
 */

declare(strict_types=1);

const NODELIST_URL = 'https://nodelist.5001.ru/download/latest?domain=fidonet';
const MAX_DOWNLOAD_BYTES = 20 * 1024 * 1024;

function fail(string $message, int $exitCode = 1): void
{
    fwrite(STDERR, "Error: {$message}\n");
    exit($exitCode);
}

/** Fetch an HTTP(S) URL, following redirects and bounding the response size. */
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
            CURLOPT_USERAGENT => 'WordPress-FTN-POC/1.0 (PHP CLI)',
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
            fail('Download failed: ' . ($error !== '' ? $error : 'cURL error'));
        }
        if ($status < 200 || $status >= 300) {
            fail("Download returned HTTP {$status}.");
        }
        if ($body === '') {
            fail('The download was empty.');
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
            'header' => "User-Agent: WordPress-FTN-POC/1.0 (PHP CLI)\r\nAccept-Encoding: gzip\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $context, 0, MAX_DOWNLOAD_BYTES + 1);
    if ($body === false) {
        fail('Download failed. Enable PHP cURL or check that HTTPS access is available.');
    }
    if (strlen($body) > MAX_DOWNLOAD_BYTES) {
        fail('The response exceeded the 20 MiB safety limit.');
    }
    if (isset($http_response_header) && preg_match('/^HTTP\/\S+\s+(\d{3})/', end($http_response_header), $m)) {
        $status = (int) $m[1];
        if ($status < 200 || $status >= 300) {
            fail("Download returned HTTP {$status}.");
        }
    }
    if ($body === '') {
        fail('The download was empty.');
    }

    // Some PHP stream wrappers do not transparently decode a gzip response.
    if (strncmp($body, "\x1f\x8b", 2) === 0) {
        $decoded = @gzdecode($body, MAX_DOWNLOAD_BYTES);
        if ($decoded === false) {
            fail('The server returned invalid gzip data.');
        }
        $body = $decoded;
    }

    return $body;
}

/** If needed, extract the text nodelist from ZIP or gzip bytes. */
function unpackNodelist(string $bytes): string
{
    // ZIP local-file or empty-archive signatures.
    if (strncmp($bytes, "PK\x03\x04", 4) === 0 || strncmp($bytes, "PK\x05\x06", 4) === 0) {
        if (!class_exists(ZipArchive::class)) {
            fail('The server returned a ZIP archive, but PHP ZipArchive is unavailable. Install/enable php-zip.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'ftn-nodelist-');
        if ($tmp === false) {
            fail('Could not create a temporary file to inspect the ZIP archive.');
        }
        try {
            if (file_put_contents($tmp, $bytes) === false) {
                fail('Could not write the temporary ZIP archive.');
            }
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                fail('The downloaded ZIP archive could not be opened.');
            }
            $text = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name !== false && preg_match('~(?:^|/)NODELIST\.\d{3}$~i', $name)) {
                    $text = $zip->getFromIndex($i);
                    break;
                }
            }
            $zip->close();
            if (!is_string($text) || $text === '') {
                fail('The ZIP archive did not contain a NODELIST.### text file.');
            }
            return $text;
        } finally {
            @unlink($tmp);
        }
    }

    if (strncmp($bytes, "\x1f\x8b", 2) === 0) {
        $decoded = @gzdecode($bytes, MAX_DOWNLOAD_BYTES);
        if ($decoded === false) {
            fail('The downloaded gzip file could not be decoded.');
        }
        return $decoded;
    }

    return $bytes;
}

function isColoradoLocation(string $location): bool
{
    // Nodelist locations conventionally replace spaces with underscores.
    // Match CO as a complete token to avoid false matches inside other words.
    return (bool) preg_match('/(?:^|[_\s.,-])(?:CO|COLORADO)(?:$|[_\s.,-])/i', trim($location));
}

$bytes = unpackNodelist(fetchUrl(NODELIST_URL));
$prefix = strtolower(substr($bytes, 0, 500));
if (strpos($prefix, '<html') !== false || strpos($prefix, '<!doctype') !== false) {
    fail('The download appears to be an HTML page rather than a nodelist.');
}

$zone = null;
$net = null;
$matches = [];
$lineNumber = 0;

foreach (preg_split('/\r\n|\n|\r/', $bytes) as $line) {
    $lineNumber++;
    $line = trim($line);
    if ($line === '' || $line[0] === ';') {
        continue;
    }

    // FTS-5000 records are comma-delimited. The nodelist uses underscores
    // instead of spaces in fields, so ordinary CSV parsing is sufficient.
    $fields = str_getcsv($line, ',', '"', '\\');
    if (count($fields) < 6) {
        continue;
    }

    $keyword = trim((string) ($fields[0] ?? ''));
    $numberText = trim((string) ($fields[1] ?? ''));
    $number = ctype_digit($numberText) ? (int) $numberText : null;
    if ($number === null) {
        continue;
    }

    if (strcasecmp($keyword, 'Zone') === 0) {
        $zone = $number;
        // Zone administrative nodes use the zone number as their net.
        $net = $number;
        continue;
    }
    if (strcasecmp($keyword, 'Region') === 0 || strcasecmp($keyword, 'Host') === 0) {
        $net = $number;
        continue;
    }
    if (strcasecmp($keyword, 'Hub') === 0) {
        // Hub rows are hierarchy markers and duplicate the hub node's entry.
        continue;
    }

    if ($zone !== 1 || $net === null) {
        continue;
    }

    $location = trim((string) ($fields[3] ?? ''));
    if (!isColoradoLocation($location)) {
        continue;
    }

    $status = $keyword === '' ? 'Active' : $keyword;
    $systemName = trim((string) ($fields[2] ?? ''));
    $sysop = trim((string) ($fields[4] ?? ''));
    $address = sprintf('%d:%d/%d', $zone, $net, $number);
    $matches[] = [$address, $status, $systemName, $location, $sysop, $lineNumber];
}

if ($matches === []) {
    fwrite(STDERR, "No Colorado entries were found in the downloaded Zone 1 nodelist.\n");
    fwrite(STDERR, "This script identifies Colorado by CO/COLORADO in the nodelist location field.\n");
    exit(2);
}

printf("FidoNet Zone 1 Colorado node entries (%d found)\n", count($matches));
printf("Source: %s\n\n", NODELIST_URL);
printf("%-14s %-8s %-28s %-22s %s\n", 'Address', 'Status', 'System', 'Location', 'Sysop');
printf("%s\n", str_repeat('-', 110));
foreach ($matches as [$address, $status, $systemName, $location, $sysop]) {
    printf("%-14s %-8s %-28s %-22s %s\n", $address, $status, $systemName, $location, $sysop);
}
