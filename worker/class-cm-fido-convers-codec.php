<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** JNOS Convers host-link wire framing; transport and routing are handled separately. */
final class CM_FIDO_Convers_Codec
{
    private const PREFIX = "/\xff\x80";
    private const MAX_LINE = 255;
    private string $input = '';

    /** @return array<int,array<string,mixed>> */
    public function feed(string $bytes): array
    {
        $this->input .= $bytes;
        $events = [];
        while (($end = strpos($this->input, "\n")) !== false) {
            if ($end > self::MAX_LINE) {
                throw new UnexpectedValueException('Convers line exceeds maximum length.');
            }
            $line = rtrim(substr($this->input, 0, $end), "\r");
            $this->input = substr($this->input, $end + 1);
            if ($line === '') {
                continue;
            }
            if (!str_starts_with($line, self::PREFIX)) {
                throw new UnexpectedValueException('Invalid Convers host record.');
            }
            $record = substr($line, strlen(self::PREFIX));
            if (!preg_match('/^([A-Za-z]+)(?: (.*))?$/D', $record, $match)) {
                throw new UnexpectedValueException('Malformed Convers host record.');
            }
            $type = strtoupper($match[1]);
            $args = $match[2] ?? '';
            switch ($type) {
                case 'HOST':
                    $fields = preg_split('/ +/', $args, 3);
                    if (!self::validName($fields[0] ?? '') || preg_match('/[\x00-\x1f\x7f]/', $args)) {
                        throw new UnexpectedValueException('Invalid Convers host.');
                    }
                    $events[] = ['type' => $type, 'host' => $fields[0],
                        'version' => $fields[1] ?? '', 'features' => $fields[2] ?? ''];
                    break;
                case 'USER':
                    $fields = preg_split('/ +/', $args, 6);
                    if (count($fields) < 5 || !self::validName($fields[0]) || !self::validName($fields[1])
                        || !preg_match('/^[0-9]{1,20}$/D', $fields[2])
                        || !self::validChannel($fields[3], true) || !self::validChannel($fields[4], true)) {
                        throw new UnexpectedValueException('Invalid Convers user record.');
                    }
                    $events[] = ['type' => $type, 'user' => $fields[0], 'host' => $fields[1],
                        'timestamp' => $fields[2], 'from_channel' => (int) $fields[3],
                        'to_channel' => (int) $fields[4], 'data' => $fields[5] ?? ''];
                    break;
                case 'CMSG':
                    $fields = preg_split('/ +/', $args, 3);
                    if (count($fields) !== 3 || !self::validName($fields[0])
                        || !self::validChannel($fields[1]) || !self::validText($fields[2])) {
                        throw new UnexpectedValueException('Invalid Convers channel message.');
                    }
                    $events[] = ['type' => $type, 'from' => $fields[0],
                        'channel' => (int) $fields[1], 'text' => $fields[2]];
                    break;
                case 'UMSG':
                    $fields = preg_split('/ +/', $args, 3);
                    if (count($fields) !== 3 || !self::validName($fields[0])
                        || !self::validName($fields[1]) || !self::validText($fields[2])) {
                        throw new UnexpectedValueException('Invalid Convers directed message.');
                    }
                    $events[] = ['type' => $type, 'from' => $fields[0], 'to' => $fields[1], 'text' => $fields[2]];
                    break;
                case 'PING':
                case 'PONG':
                case 'LOOP':
                case 'UDAT':
                case 'TOPI':
                case 'INVI':
                    if (preg_match('/[\x00-\x1f\x7f]/', $args)) {
                        throw new UnexpectedValueException('Invalid Convers control record.');
                    }
                    $events[] = ['type' => $type, 'args' => $args];
                    break;
                default:
                    $events[] = ['type' => 'UNKNOWN', 'command' => $type];
                    break;
            }
        }
        if (strlen($this->input) > self::MAX_LINE) {
            throw new UnexpectedValueException('Convers line exceeds maximum length.');
        }
        return $events;
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,9}$/D', $name) === 1;
    }

    private static function validChannel(string $value, bool $leave = false): bool
    {
        return preg_match('/^-?[0-9]{1,5}$/D', $value) === 1
            && (int) $value >= ($leave ? -1 : 0) && (int) $value <= 32767;
    }

    private static function validText(string $value): bool
    {
        return $value !== '' && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1;
    }

    public static function record(string $type, array $fields): string
    {
        if (!in_array($type, ['HOST', 'USER', 'CMSG', 'UMSG', 'PING', 'PONG', 'LOOP', 'UDAT'], true)) {
            throw new InvalidArgumentException('Unsupported Convers record.');
        }
        foreach ($fields as $field) {
            if (!is_string($field) || !self::validText($field)) {
                throw new InvalidArgumentException('Invalid Convers record field.');
            }
        }
        $line = self::PREFIX . $type . ($fields ? ' ' . implode(' ', $fields) : '');
        if (strlen($line) > self::MAX_LINE) {
            throw new InvalidArgumentException('Convers record exceeds maximum length.');
        }
        return $line . "\n";
    }
}
