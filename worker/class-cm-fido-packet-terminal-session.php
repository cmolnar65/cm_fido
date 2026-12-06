<?php
declare(strict_types=1);

/** Terminal state for one Port 2 connection. */
final class CM_FIDO_Packet_Terminal_Session
{
    private const NODE_HELP = 'BBS CHAT CONNECT BYE INFO NODES LINKS PORTS ROUTES USERS MHEARD';
    private const MAIL_HELP = [
        'A - Abort pending output',
        'B - Log off',
        'CMSPASS - Set the CMS password (deferred)',
        'D n - Mark NTS traffic delivered (pending)',
        'HOMEBBS - View or set your home BBS (pending)',
        'INFO - Show station information',
        'I call - Search the white pages by callsign, with optional wildcards (pending)',
        'I@ bbs / IZ zip / IH route - Search by BBS, postcode, or hierarchical route (pending)',
        'K n / KM - Delete a message or your read messages (pending)',
        'L / LR - List new messages, newest or oldest first (pending)',
        'LM / L> call / L< call / L@ bbs - List mine, to, from, or routed via (pending)',
        'LL n / L n-n - List one message or a range (pending)',
        'LN LY LH LK LF L$ LD - Filter by message status (pending)',
        'LB LP LT / LC - Filter by type or list active bulletin destinations (pending)',
        'List filters can be combined, for example LMP, LMN, or LB< G8BPQ.',
        'LISTFILES / FILES - List files (pending)',
        'N name - Set your name (pending)',
        'NODE - Return to the node prompt',
        'OP n - Set the number of lines per page (pending)',
        'PASS - Set your BBS password (pending)',
        'POLLRMS - Manage RMS polling preferences (deferred)',
        'Q location - Set your QTH (pending)',
        'R n / RM / RMR - Read a message or new mail to you (pending)',
        'READ name - Read a file (pending)',
        'S / SP / SB / ST - Send personal mail, a bulletin, or NTS traffic (pending)',
        'SR n / SC n - Reply to or copy a message (pending)',
        'X - Toggle expert mode for this session',
        'YAPP - Download a file using YAPP (pending)',
    ];

    private const NODE_PENDING = [
        'CHAT', 'CONNECT', 'NC', 'NODES', 'LINKS', 'ROUTES', 'USERS', 'MHEARD',
        'MHU', 'MHL', 'MHV', 'MHUV', 'MHLV', 'AXMHEARD', 'STATS', 'STREAMS',
        'CQ', 'LISTEN', 'L4T1', 'PACLEN', 'IDLETIME', 'UNPROTO', 'DUMP',
        'APRS', 'ATTACH', 'RADIO', 'AXRESOLVER', 'TELSTATUS', 'NRR', 'NPING',
        'PING', 'AGWSTATUS', 'ARP', 'NAT', 'IPROUTE', 'UZ7HO', 'QTSM',
    ];
    private const MAIL_PENDING = [
        'D', 'HOMEBBS', 'I', 'I@', 'IZ', 'IH', 'K', 'KM', 'L', 'LR', 'LM',
        'L>', 'L<', 'L@', 'LL', 'LN', 'LY', 'LH', 'LK', 'LF', 'L$', 'LD',
        'LB', 'LP', 'LT', 'LC', 'FILES', 'LISTFILES', 'N', 'OP', 'PASS',
        'Q', 'R', 'RM', 'RMR', 'READ', 'S', 'SP', 'SB', 'ST', 'SR', 'SC', 'YAPP',
    ];

    public string $output = '';
    public bool $closing = false;
    public int $lastInput;
    private array $station;
    private bool $telnet;
    private bool $mail = false;
    private bool $expert = false;
    private string $line = '';
    private bool $lineTooLong = false;
    private bool $afterCr = false;
    private int $telnetState = 0;
    private int $negotiation = 0;

    public function __construct(array $station, bool $telnet = true)
    {
        $this->station = $station;
        $this->telnet = $telnet;
        $this->lastInput = time();
        if ($this->telnet) {
            $this->output = "\xFF\xFB\x03"; // WILL SUPPRESS-GO-AHEAD
        }
        $this->printLine($station['node'] . ' packet node');
        if ($station['welcome'] !== '') {
            $this->printLine($station['welcome']);
        }
        $this->printLine('Guest terminal. Enter ? for node commands.');
        $this->prompt();
    }

    public function receive(string $bytes): void
    {
        $this->lastInput = time();
        foreach (str_split($bytes) as $byte) {
            if ($this->closing) {
                return;
            }
            if (!$this->telnet || !$this->consumeTelnet(ord($byte))) {
                $this->acceptCharacter($byte);
            }
            if (strlen($this->output) > 65536) {
                $this->output = '';
                $this->printLine('Terminal output limit reached.');
                $this->closing = true;
            }
        }
    }

    private function consumeTelnet(int $byte): bool
    {
        // Telnet control sequences may span multiple socket reads.
        switch ($this->telnetState) {
            case 0:
                if ($byte !== 255) {
                    return false;
                }
                $this->telnetState = 1;
                break;
            case 1:
                if ($byte === 250) {
                    $this->telnetState = 3;
                } elseif ($byte >= 251 && $byte <= 254) {
                    $this->telnetState = 2;
                    $this->negotiation = $byte;
                } else {
                    $this->telnetState = 0;
                    if ($byte === 245) { // IAC AO
                        $this->output = '';
                        $this->prompt();
                    }
                }
                break;
            case 2:
                if ($this->negotiation === 253 && $byte !== 3) {
                    $this->output .= "\xFF\xFC" . chr($byte);
                } elseif ($this->negotiation === 251) {
                    $this->output .= "\xFF\xFE" . chr($byte);
                }
                $this->telnetState = 0;
                break;
            case 3:
                if ($byte === 255) {
                    $this->telnetState = 4;
                }
                break;
            case 4:
                $this->telnetState = $byte === 240 ? 0 : 3;
                break;
        }
        return true;
    }

    private function acceptCharacter(string $byte): void
    {
        if ($this->afterCr) {
            $this->afterCr = false;
            if ($byte === "\n" || $byte === "\0") {
                return;
            }
        }
        if ($byte === "\r" || $byte === "\n") {
            $this->afterCr = $byte === "\r";
            if ($this->lineTooLong) {
                $this->printLine('Command too long.');
                $this->prompt();
            } else {
                $this->dispatch(trim($this->line));
            }
            $this->line = '';
            $this->lineTooLong = false;
        } elseif ($byte === "\x08" || $byte === "\x7F") {
            $this->line = substr($this->line, 0, -1);
        } elseif (ord($byte) >= 32 && ord($byte) <= 126 && !$this->lineTooLong) {
            if (strlen($this->line) >= 512) {
                $this->lineTooLong = true;
            } else {
                $this->line .= $byte;
            }
        }
    }

    private function dispatch(string $line): void
    {
        [$word] = explode(' ', $line, 2);
        $command = strtoupper($word);
        if (!$this->mail) {
            $aliases = [
                'B' => 'BYE', 'C' => 'CONNECT', 'H' => 'HELP', 'I' => 'INFO',
                'L' => 'LINKS', 'M' => 'MHEARD', 'N' => 'NODES', 'P' => 'PORTS',
                'Q' => 'QUIT', 'R' => 'ROUTES', 'S' => 'STATS', 'U' => 'USERS', 'V' => 'VERSION',
            ];
            $command = $aliases[$command] ?? $command;
        }
        if ($command === 'BYE' || $command === 'QUIT' || ($this->mail && $command === 'B')) {
            $this->printLine('73');
            $this->closing = true;
            return;
        }
        if ($this->mail) {
            $this->dispatchMail($command);
        } else {
            $this->dispatchNode($command);
        }
        $this->prompt();
    }

    private function dispatchNode(string $command): void
    {
        switch ($command) {
            case '':
                return;
            case '?':
            case 'HELP':
                $this->printLine(self::NODE_HELP);
                $this->printLine('VERSION and HELP are also available. Node links and applications require further setup.');
                return;
            case 'BBS':
                $this->mail = true;
                $this->printLine($this->station['node'] . '} Connected to BBS');
                if (!$this->expert) {
                    $this->printLine('Welcome to ' . $this->station['bbs'] . '. Enter ? for BBS commands.');
                }
                return;
            case 'INFO':
                $this->printInfo();
                return;
            case 'PORTS':
                $this->printLine('1 AX/IP/UDP');
                $this->printLine('2 ' . $this->station['port_id']);
                return;
            case 'VERSION':
                $this->printLine('Fido For WordPress ' . $this->station['version']);
                return;
        }
        $this->printLine(in_array($command, self::NODE_PENDING, true)
            ? 'This node command is unavailable in the guest terminal.'
            : 'Unknown node command. Enter ? for help.');
    }

    private function dispatchMail(string $command): void
    {
        switch ($command) {
            case '':
                return;
            case '?':
            case 'HELP':
                $this->printLine(implode("\n", self::MAIL_HELP));
                return;
            case 'A':
                $this->output = '';
                return;
            case 'NODE':
                $this->mail = false;
                return;
            case 'INFO':
                $this->printInfo();
                return;
            case 'X':
                $this->expert = !$this->expert;
                $this->printLine($this->expert ? 'Expert mode on.' : 'Expert mode off.');
                return;
            case 'CMSPASS':
            case 'POLLRMS':
                $this->printLine('CMS and RMS support are deferred.');
                return;
        }
        $listCommand = preg_match('/^L[RM<>@LNYHKF$DBPTC]*$/D', $command) === 1;
        $this->printLine($listCommand || in_array($command, self::MAIL_PENDING, true)
            ? 'This BBS command is unavailable in the guest terminal.'
            : 'Unknown BBS command. Enter ? for help.');
    }

    private function printInfo(): void
    {
        $this->printLine($this->station['info'] !== '' ? $this->station['info'] : $this->station['node']);
    }

    private function printLine(string $text): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $this->output .= $this->telnet ? str_replace("\n", "\r\n", $text) . "\r\n" : $text . "\n";
    }

    private function prompt(): void
    {
        $this->output .= $this->mail ? 'de ' . $this->station['bbs'] . '> ' : $this->station['node'] . '} ';
    }
}
