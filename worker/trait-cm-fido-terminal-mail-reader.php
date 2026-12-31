<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

/** ANSI-only lists and reader for an interactive Internet terminal. */
trait CM_FIDO_Terminal_Mail_Reader
{
    private ?array $reader = null;
    private float $readerEscapeAt = 0.0;

    private function openReader(string $command, string $argument, ?bool $unread = null): bool
    {
        if (!$this->menuEnabled() || (!in_array($command, ['L', 'LP', 'R', 'RP'], true))
            || (($command === 'L' || $command === 'LP') && $argument !== '')
            || (($command === 'R' || $command === 'RP') && !preg_match('/^[1-9][0-9]{0,9}$/D', $argument))) {
            return false;
        }
        $area = '';
        if ($this->fido && in_array($command, ['L', 'R'], true)) {
            $owner = $this->fidoOwner();
            if (!$owner || $this->netmailAuditMailbox !== null) {
                return false;
            }
            $area = $this->fidoArea;
            if ($area !== '' && !CM_FIDO_EchoMail::terminal_area($area, $owner)) {
                return false;
            }
            $kind = $area === '' ? 'netmail' : 'echo';
        } elseif ($this->mail && ($this->terminalCaller || $this->packetProfile())) {
            $area = in_array($command, ['LP', 'RP'], true) ? '' : $this->bulletinArea;
            $kind = $area === '' ? 'personal' : 'bulletin';
        } else {
            return false;
        }
        $unread ??= ($this->callerPreferences()['reader'] ?? '') === 'unread';
        if ($kind === 'personal' && $this->usesLocalCallerMailbox()) {
            $unread = false;
        }
        $this->reader = [
            'kind' => $kind, 'area' => $area, 'rows' => [], 'index' => 0, 'more' => true,
            'before' => PHP_INT_MAX, 'unread' => $unread, 'message' => null, 'id' => 0,
            'offset' => 0, 'headers' => false, 'notice' => '',
        ];
        $this->appendReaderRows();
        if ($argument === '') {
            $this->drawReader();
            return true;
        }
        foreach ($this->reader['rows'] as $index => $row) {
            if ((int) $row->id === (int) $argument) {
                $this->reader['index'] = $index;
                break;
            }
        }
        $this->selectReaderMessage((int) $argument);
        return true;
    }

    private function appendReaderRows(): void
    {
        $state = &$this->reader;
        $before = $state['before'];
        $unread = $state['unread'];
        if ($state['kind'] === 'netmail') {
            $owner = $this->fidoOwner();
            $rows = $owner ? CM_FIDO_Messages::terminal_reader_rows($owner, $before, $unread) : [];
            if ($rows === null) {
                $state['notice'] = 'NetMail unavailable. Press L to retry.';
                $rows = [];
            }
        } elseif ($state['kind'] === 'echo') {
            $owner = $this->fidoOwner();
            $area = $owner ? CM_FIDO_EchoMail::terminal_area($state['area'], $owner) : null;
            $rows = $owner && $area ? CM_FIDO_EchoMail::terminal_reader_rows($owner, $area, $before, $unread) : [];
        } elseif ($state['kind'] === 'bulletin') {
            $rows = CM_FIDO_Packet_Bulletins::terminal_reader_rows(CM_FIDO_Packet_Bulletins::reader_id($this->userId, $this->packetId), $state['area'], $before, $unread);
        } elseif ($this->usesLocalCallerMailbox()) {
            $rows = (array) CM_FIDO_Terminal_Callers::mail($this->packetId, 0, false, 1, $before - 1, $unread);
        } else {
            $rows = $this->nativePacketId()
                ? CM_FIDO_Packet_Users::nativeRows($this->packetId, 1, $before - 1, false, $unread, 51)
                : CM_FIDO_Packet_Users::terminal_reader_rows($this->userId, $before, $unread);
        }
        $page = array_slice($rows, 0, 50);
        $state['more'] = count($rows) > 50 || ($this->usesLocalCallerMailbox() && $state['kind'] === 'personal' && count($rows) === 50);
        if ($page !== []) {
            $state['before'] = (int) end($page)->id;
            array_push($state['rows'], ...$page);
        }
    }

    private function selectReaderMessage(int $id): bool
    {
        $state = &$this->reader;
        $message = null;
        if ($state['kind'] === 'netmail') {
            $owner = $this->fidoOwner();
            $row = $owner ? CM_FIDO_Messages::terminal_reader_message($owner, $id) : null;
            if ($row) {
                $message = [
                    'subject' => $row->subject, 'from' => $row->from_name, 'to' => $row->to_name,
                    'date' => CM_FIDO_Packed_Message::origin_time($row->ftn_date),
                    'body' => $row->body, 'unverified' => !empty($row->is_unverified),
                    'headers' => 'MSGID: ' . $row->msgid . "\nOrigin: " . $row->origin_address
                        . "\nDestination: " . $row->destination_address . "\nFTN date: " . $row->ftn_date,
                    'reply' => !$this->pendingCaller && CM_FIDO_Messages::canonical_aka((string) $row->origin_address) !== null,
                ];
            }
        } elseif ($state['kind'] === 'echo') {
            $owner = $this->fidoOwner();
            $area = $owner ? CM_FIDO_EchoMail::terminal_area($state['area'], $owner) : null;
            $row = $owner && $area ? CM_FIDO_EchoMail::terminal_message($owner, $area, $id, !$this->pendingCaller) : null;
            if ($row) {
                $controls = json_decode((string) ($row->control_data ?? ''), true);
                $headers = ['MSGID: ' . ($row->msgid ?? ''), 'Origin: ' . ($row->origin_address ?? '')];
                foreach (['kludges' => '', 'seen_by' => 'SEEN-BY: ', 'path' => 'PATH: '] as $key => $prefix) {
                    foreach ((array) ($controls[$key] ?? []) as $value) {
                        if (is_scalar($value) && $value !== '') {
                            $headers[] = $prefix . $value;
                        }
                    }
                }
                $message = [
                    'subject' => $row->subject, 'from' => $row->author_name, 'to' => $state['area'],
                    'date' => CM_FIDO_Packed_Message::origin_time($row->ftn_date), 'body' => $row->body, 'headers' => implode("\n", array_unique($headers)),
                    'reply' => !$this->pendingCaller && CM_FIDO_EchoMail::terminal_can_post($owner, $area),
                ];
            }
        } else {
            $profile = $this->packetProfile();
            $row = null;
            $canReply = false;
            if ($state['kind'] === 'bulletin' && ($profile || $this->terminalCaller)) {
                $row = CM_FIDO_Packet_Bulletins::terminal_reader_message(CM_FIDO_Packet_Bulletins::reader_id($this->userId, $this->packetId), $state['area'], $id);
                $canReply = $row && !empty($profile->permit_email)
                    && CM_FIDO_Packet_Bulletins::reply_callsign((string) $row->from_field) !== '';
            } elseif ($state['kind'] === 'personal') {
                $row = $this->usesLocalCallerMailbox() ? CM_FIDO_Terminal_Callers::mail($this->packetId, $id)
                    : CM_FIDO_Packet_Users::terminal_reader_message($this->userId, $id, $this->nativePacketId());
                $canReply = !empty($profile->permit_email);
            }
            if ($row) {
                $headers = [];
                if (!empty($row->bid_key)) {
                    $headers[] = 'BID: ' . $row->bid_key;
                }
                if (!empty($row->at_route)) {
                    $headers[] = 'Route: ' . $row->at_route;
                }
                if (!empty($row->raw_headers)) {
                    $headers[] = $row->raw_headers;
                }
                $message = [
                    'subject' => $row->subject, 'from' => $row->from_field ?? 'SYSOP',
                    'to' => $row->to_area ?? $row->to_field ?? $this->callsign,
                    'date' => $row->sent_at ?? $row->created_at ?? '', 'body' => $row->body,
                    'headers' => implode("\n", $headers), 'reply' => $canReply,
                ];
            }
        }
        if (!$message) {
            $state['notice'] = 'Message unavailable.';
            $this->drawReader();
            return false;
        }
        $source = in_array($state['kind'], ['echo', 'netmail'], true) ? ($row->ansi_source ?? null) : null;
        $rendered = CM_FIDO_ANSI::render((string) $message['body'], $source);
        $message['body'] = $rendered['plain'] ?? $message['body'];
        $message['runs'] = $rendered['lines'] ?? [];
        $state['id'] = $id;
        $state['message'] = $message;
        $state['offset'] = 0;
        if (isset($state['rows'][$state['index']]) && (int) $state['rows'][$state['index']]->id === $id
            && !($this->pendingCaller && $state['kind'] === 'echo')) {
            $state['rows'][$state['index']]->unread = false;
        }
        $this->drawReader();
        return true;
    }

    /** Search just the authorized rows already in the list. Never fetch or mark a body. */
    private function findReaderHeader(string $term): void
    {
        $state = &$this->reader;
        $count = count($state['rows']);
        if ($term !== '') {
            for ($offset = 1; $offset <= $count; ++$offset) {
                $index = ($state['index'] + $offset) % $count;
                $row = $state['rows'][$index];
                if (stripos($row->from_field.' '.$row->subject,$term) !== false) {
                    $state['index'] = $index;
                    $this->drawReader();
                    return;
                }
            }
        }
        $state['notice'] = $term === '' ? 'FIND sender or subject' : 'No match in loaded headers. Page down to load more.';
        $this->drawReader();
    }

    private function readerKey(string $key): void
    {
        if ($this->terminalCaller && !$this->refreshCallerAccess()) {
            $this->reader = null;
            return;
        }
        $state = &$this->reader;
        if ($key === 'REFRESH') {
            $state['message'] = null;
            $state['headers'] = false;
            $this->resetReaderRows();
        } elseif ($key === 'ESC') {
            if ($state['message'] === null) {
                $this->reader = null;
                if ($this->automaticMenuEnabled()) {
                    $this->openMenu(true);
                } else {
                    $this->clearCallerDisplay();
                }
                $this->prompt();
                return;
            }
            $state['message'] = null;
            $state['headers'] = false;
        } elseif ($state['message'] === null) {
            if ($key === 'ENTER' && isset($state['rows'][$state['index']])) {
                $this->selectReaderMessage((int) $state['rows'][$state['index']]->id);
                return;
            }
            if ($key === 'U' && $this->readerCanFilter()) {
                $state['unread'] = !$state['unread'];
                $this->resetReaderRows();
            } elseif (in_array($key, ['UP', 'DOWN', 'PGUP', 'PGDN'], true)) {
                $step = str_starts_with($key, 'PG') ? $this->readerListHeight() : 1;
                $this->moveReaderSelection($state['index'] + (in_array($key, ['UP', 'PGUP'], true) ? -$step : $step));
            }
        } elseif ($key === 'H') {
            $state['headers'] = !$state['headers'];
            $state['offset'] = 0;
        } elseif ($key === 'R' && $state['message']['reply']) {
            $command = ['netmail' => 'REPLY', 'echo' => 'REPLY', 'bulletin' => 'REPLY', 'personal' => 'SRP'][$state['kind']];
            $id = $state['id'];
            $this->dispatch($command . ' ' . $id);
            return;
        } elseif ($key === 'N' || $key === 'P') {
            $index = $state['index'];
            $this->moveReaderSelection($index + ($key === 'N' ? 1 : -1));
            if ($index !== $state['index']) {
                if (!$this->selectReaderMessage((int) $state['rows'][$state['index']]->id)) {
                    $state['index'] = $index;
                }
                return;
            }
        } elseif (in_array($key, ['UP', 'DOWN', 'PGUP', 'PGDN'], true)) {
            $step = str_starts_with($key, 'PG') ? $this->readerHeight(true) : 1;
            $state['offset'] = max(0, $state['offset'] + (in_array($key, ['UP', 'PGUP'], true) ? -$step : $step));
        }
        $this->drawReader();
    }

    private function resetReaderRows(): void
    {
        $this->reader['rows'] = [];
        $this->reader['before'] = PHP_INT_MAX;
        $this->reader['index'] = 0;
        $this->appendReaderRows();
    }

    private function moveReaderSelection(int $index): void
    {
        if ($index >= count($this->reader['rows']) && $this->reader['more']) {
            $this->appendReaderRows();
        }
        $this->reader['index'] = max(0, min(count($this->reader['rows']) - 1, $index));
    }

    private function readerHeight(bool $detail): int
    {
        $rows = $this->callerRows();
        $reserved = !$detail ? 4 : ($this->splitMonitor() && $rows > 8 ? 7 : 6);
        if ($detail && !empty($this->reader['message']['unverified'])) {
            ++$reserved;
        }
        return max(1, $rows - $reserved);
    }

    /** Visible rows in the list, accounting for its title and optional column headings. */
    private function readerListHeight(): int
    {
        $state = $this->reader;
        $location = match ($state['kind']) {
            'netmail' => 'FidoNet > NetMail',
            'echo' => 'FidoNet > ' . $state['area'],
            'bulletin' => 'Bulletins > ' . $state['area'],
            'personal' => 'Packet BBS > Personal Mail',
        };
        $title = $location . ' | ' . ($state['unread'] ? 'Unread only' : 'All messages');
        $heading = in_array($state['kind'], ['echo', 'netmail', 'bulletin'], true) && $this->columns >= 68;
        return max(1, $this->readerHeight(false)
            - (strlen($title) > $this->columns - 2 ? 1 : 0) - ($heading ? 1 : 0));
    }

    /** Fit and pad one untrusted field by terminal cell width. */
    private function readerColumn(string $text, int $width): string
    {
        $text = self::cleanOutput(str_replace(["\r", "\n", "\t"], ' ', $text));
        preg_match_all('/\\X/u', $text, $matches);
        $result = '';
        $used = 0;
        foreach ($matches[0] ?? [] as $character) {
            $cells = function_exists('mb_strwidth') ? max(1, mb_strwidth($character, 'UTF-8')) : 1;
            if ($used + $cells > $width) {
                break;
            }
            $result .= $character;
            $used += $cells;
        }
        return $result . str_repeat(' ', $width - $used);
    }

    private function readerCanFilter(): bool
    {
        return !$this->usesLocalCallerMailbox() || in_array($this->reader['kind'], ['netmail', 'echo', 'bulletin'], true);
    }

    private function drawReader(): void
    {
        $state = &$this->reader;
        $location = match ($state['kind']) {
            'netmail' => 'FidoNet > NetMail',
            'echo' => 'FidoNet > ' . $state['area'],
            'bulletin' => 'Bulletins > ' . $state['area'],
            'personal' => 'Packet BBS > Personal Mail',
        };
        $ftn = in_array($state['kind'], ['echo', 'netmail'], true);
        $this->clearCallerDisplay();
        $this->output .= $this->terminalColor('information');
        if ($state['message'] === null) {
            $mode = $state['unread'] ? 'Unread only' : 'All messages';
            $title = $location . ' | ' . $mode;
            if (strlen($title) > $this->columns - 2) {
                $this->printLine($this->displayLabel($location));
                $this->printLine($mode);
            } else {
                $this->printLine($title);
            }
            $this->output .= "\x1b[0m";
            $columns = in_array($state['kind'], ['echo', 'netmail', 'bulletin'], true) && $this->columns >= 68;
            if ($columns) {
                $this->terminalColoredLine('information',
                    sprintf('%10s %2s %-14s %-16s %s', 'No.', 'St', 'From', $ftn ? 'Origin date/time' : 'Date/Time UTC', 'Subject'));
            }
            $height = $this->readerListHeight();
            $start = intdiv($state['index'], $height) * $height;
            foreach (array_slice($state['rows'], $start, $height, true) as $index => $row) {
                $this->output .= $index === $state['index'] ? $this->terminalSelection() : $this->terminalColor('menu');
                $date = $ftn ? CM_FIDO_Packed_Message::origin_time($row->ftn_date)
                    : $this->readerDate((string) ($row->sent_at ?? ''));
                preg_match_all('/\X/u', (string) $row->from_field, $sender);
                $from = implode('', array_slice($sender[0] ?? [], 0, 14));
                $subject = (string) $row->subject ?: '(no subject)';
                if ($columns) {
                    $label = sprintf('%10s %2s ', (string) $row->id, empty($row->unread) ? '' : '*')
                        . $this->readerColumn((string) $row->from_field, 14) . ' '
                        . $this->readerColumn(substr($date, 0, 16), 16) . ' ';
                } else {
                    $label = (empty($row->unread) ? '  ' : '* ') . $row->id . ' ';
                    if ($ftn) {
                        $label .= $date . ' ' . ($this->columns >= 50 ? $from . ' ' : '');
                    } elseif ($this->columns >= 50) {
                        $label .= $from . ' ' . substr($date, 0, 10) . ' ';
                    }
                }
                $this->printLine($columns ? rtrim($this->readerColumn($label . $subject, $this->columns - 2))
                    : $this->displayLabel($label . $subject));
                $this->output .= "\x1b[0m";
            }
            $empty = $state['unread'] ? 'No unread messages. Press U to show all.' : 'No messages in this mailbox.';
            $this->terminalColoredLine($state['rows'] === [] ? 'information' : 'navigation',
                $this->displayLabel($state['notice'] ?: ($state['rows'] === [] ? $empty : 'Arrows/Pg  Enter Read  Esc Menu  FIND text')));
            $state['notice'] = '';
            $toggle = $state['unread'] ? 'U Switch to All' : 'U Switch to Unread';
            $this->terminalColoredLine('navigation', $this->readerCanFilter()
                ? ($this->columns >= 32 ? $toggle . '  L Refresh' : $toggle) : 'L Refresh');
        } else {
            $msg = $state['message'];
            $this->printLine($this->displayLabel($location . ' #' . $state['id'] . ($state['headers'] ? ' [Headers]' : '')));
            $this->output .= "\x1b[0m";
            $this->printLine($this->displayLabel('Subject: ' . ($msg['subject'] ?: '(no subject)')));
            $this->printLine($this->displayLabel('From: ' . $msg['from'] . '  To: ' . $msg['to']));
            $this->printLine($this->displayLabel($ftn ? 'Origin date: ' . $msg['date'] : $this->readerDate((string) $msg['date'])));
            if (!empty($msg['unverified'])) {
                $this->printLine($this->verificationWarning());
            }
            if ($state['headers']) {
                $lines = $this->wrapReaderText($msg['headers'] ?: 'No transport headers stored.');
            } else {
                $lines = $msg['runs'] && $this->ansiDisplay()
                    ? $this->wrapAnsiLines($msg['runs'], 48000)
                    : $this->wrapReaderText((string) $msg['body']);
            }
            $height = $this->readerHeight(true);
            $state['offset'] = min($state['offset'], max(0, count($lines) - $height));
            $this->printMailLines(array_slice($lines, $state['offset'], $height));
            $actions = 'N/P Next/Prev  H Headers' . ($msg['reply'] ? ($state['kind'] === 'bulletin' ? '  R Reply to sender' : '  R Reply') : '') . '  Esc List';
            if ($this->columns < 50) {
                $actions = 'N/P H' . ($msg['reply'] ? ' R' : '') . ' Esc';
            }
            $this->terminalColoredLine('navigation', $this->displayLabel($actions));
            if ($this->callerRows() > 8) {
                $this->terminalColoredLine('navigation', ($this->columns >= 56 ? '< > Prev/Next  Up/Dn Scroll  Space/Pg Page  ' : 'Space/Pg ')
                    . ($state['offset'] + 1) . '/' . count($lines));
            }
        }
        if ($state['notice'] !== '') {
            $this->printLine($state['notice']);
            $state['notice'] = '';
        }
    }

    private function readerDate(string $date): string
    {
        $stamp = $date === '' ? false : strtotime($date . (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $date) ? ' UTC' : ''));
        return $stamp === false ? $date : gmdate('Y-m-d H:i', $stamp) . ' UTC';
    }

    private function verificationWarning(): string
    {
        return $this->columns >= 32 ? 'Sender verification incomplete.' : 'Unverified sender';
    }

    /** Use the full art width. A reset and line ending follow the last cell. */
    private function wrapAnsiLines(array $lines, int $remaining): array
    {
        $wrapped = [];
        $width = $this->columns;
        $cp437 = $this->effectiveDisplay() === 'CP437';
        foreach ($lines as $runs) {
            $row = [];
            $used = 0;
            foreach ($runs as [$text, $fg, $bg, $underline]) {
                preg_match_all('/\X/u', $text, $characters);
                $index = null;
                foreach ($characters[0] as $char) {
                    $remaining -= strlen($char);
                    if ($remaining < 0) {
                        $wrapped[] = $row;
                        return array_merge($wrapped, $this->wrapMailLines('[Message shortened for the terminal]'));
                    }
                    // CP437 maps each Unicode code point to one byte, including substitutions.
                    if ($cp437) {
                        $cells = preg_match_all('/./u', $char);
                    } elseif (function_exists('mb_strwidth')) {
                        $cells = max(1, mb_strwidth($char, 'UTF-8'));
                    } else {
                        $cells = preg_match('/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}\x{ff01}-\x{ff60}\x{1f300}-\x{1faff}]/u', $char) ? 2 : 1;
                    }
                    if ($cells > $width) {
                        $char = '?';
                        $cells = 1;
                    }
                    if ($used + $cells > $width) {
                        $wrapped[] = $row;
                        $row = [];
                        $index = null;
                        $used = 0;
                    }
                    if ($index === null) {
                        $index = count($row);
                        $row[] = ['', $fg, $bg, $underline];
                    }
                    $row[$index][0] .= $char;
                    $used += $cells;
                }
            }
            $wrapped[] = $row;
            --$remaining;
        }
        return $wrapped;
    }

    /** Strings always go through printLine. Only interpreter runs may emit SGR. */
    private function printMailLines(array $lines): void
    {
        // Leave space for the prompt and framing in the web terminal's 64 KiB queue.
        $styles = $this->ansiDisplay();
        $start = strlen($this->output);
        foreach ($lines as $line) {
            if (is_string($line)) {
                $this->printLine($line);
            } elseif ($styles) {
                $this->output .= $this->encodeDisplay(CM_FIDO_ANSI::sgr($line)) . ($this->telnet ? "\r\n" : "\n");
                if ($this->displayTransport === 'web' && strlen($this->output) > 60000) {
                    $this->output = substr($this->output, 0, $start);
                    foreach ($lines as $plain) {
                        $this->printLine(is_string($plain) ? $plain : implode('', array_column($plain, 0)));
                    }
                    return;
                }
            } else {
                $this->printLine(implode('', array_column($line, 0)));
            }
        }
    }

    private function wrapReaderText(string $text): array
    {
        $lines = [];
        $width = $this->columns - 1;
        $shortened = strlen($text) > 48000;
        $text = wp_check_invalid_utf8(substr($text, 0, 48000), true);
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            $line = str_replace("\t", '    ', self::cleanOutput($line));
            preg_match('/^(?:[ >]*> *)|^ +/u', $line, $match);
            $indent = $match[0] ?? '';
            $indent = strlen($indent) < intdiv($width, 2) ? $indent : '';
            preg_match_all('/\X/u', $line, $characters);
            $part = '';
            $cells = 0;
            $space = null;
            $preformatted = preg_match('/^ {2,}\S|\S {2,}\S/u', $line) === 1;
            foreach ($characters[0] as $character) {
                $size = function_exists('mb_strwidth') ? max(1, mb_strwidth($character, 'UTF-8')) : 1;
                if ($cells + $size > $width) {
                    if (!$preformatted && $space !== null && $space > strlen($indent)) {
                        $lines[] = substr($part, 0, $space);
                        $part = $indent . substr($part, $space + 1);
                        $cells = function_exists('mb_strwidth') ? mb_strwidth($part, 'UTF-8') : preg_match_all('/\X/u', $part);
                        if ($cells + $size > $width) {
                            $lines[] = $part;
                            $part = $indent;
                            $cells = strlen($indent);
                        }
                    } else {
                        $lines[] = $part;
                        $part = $indent;
                        $cells = strlen($indent);
                    }
                    $space = null;
                }
                if ($character === ' ') {
                    $space = strlen($part);
                }
                $part .= $character;
                $cells += $size;
            }
            $lines[] = $part;
        }
        if ($shortened) {
            $lines[] = '[Message shortened for the terminal]';
        }
        return $lines;
    }
}
