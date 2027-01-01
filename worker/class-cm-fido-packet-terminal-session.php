<?php
declare(strict_types=1);

// Outside WordPress, only the standalone CLI worker/test may load this library.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
}

if (!class_exists(CM_FIDO_ANSI::class, false)) {
    require_once dirname(__DIR__) . '/includes/class-cm-fido-ansi.php';
}
require_once dirname(__DIR__) . '/includes/class-cm-fido-packed-message.php';
require_once __DIR__ . '/trait-cm-fido-terminal-mail-reader.php';
require_once __DIR__ . '/trait-cm-fido-terminal-guide.php';
require_once __DIR__ . '/trait-cm-fido-terminal-security.php';
require_once __DIR__ . '/class-cm-fido-terminal-door.php';
require_once __DIR__ . '/class-cm-fido-terminal-download.php';
require_once __DIR__ . '/class-cm-fido-terminal-upload.php';
require_once __DIR__ . '/class-cm-fido-terminal-zmodem-upload.php';
if (!class_exists(CM_FIDO_Packet_Terminal_Activity::class,false)) {
    require_once __DIR__ . '/class-cm-fido-packet-terminal-activity.php';
}
require_once dirname(__DIR__) . '/includes/class-cm-fido-telnet-login-screen.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-terminal-screens.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-native-help.php';
require_once dirname(__DIR__) . '/includes/class-cm-fido-terminal-colors.php';

/** Terminal state for one Port 2 connection. */
final class CM_FIDO_Packet_Terminal_Session
{
    use CM_FIDO_Terminal_Mail_Reader;

    private const NODE_PENDING = [
        'MHL', 'MHV', 'MHUV', 'MHLV', 'AXMHEARD', 'STREAMS',
        'CQ', 'LISTEN', 'L4T1', 'PACLEN', 'IDLETIME', 'DUMP',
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
    private bool $packet;
    private bool $bpqTerm;
    private array $traceOptions = [];
    private array $textMonitorPorts = [];
    private array $monitorLines = [];
    private ?CM_FIDO_AX25_Link_Trace $linkTrace = null;
    private ?array $js8Console = null;
    private int $monitorPaneTop = 0;
    private array $traceCursors = [];
    private string $endpoint;
    private string $loginStage = '';
    private string $oldPassword = '';
    private string $newPassword = '';
    private array $application = [];
    private string $applicationField = '';
    private string $loginName = '';
    private int $loginFailures = 0;
    private bool $mail = false;
    private string $chatSession = '';
    private string $chatActor = '';
    private string $chatTopic = 'general';
    private int $chatAfter = 0;
    private int $chatNextPoll = 0;
    private int $chatKeepaliveAt = 0;
    private array $chatDisplay = [
        'alerts' => false, 'color' => false, 'echo' => true,
        'names' => false, 'time' => false, 'auto' => true, 'utf8' => true,
    ];
    private bool $ansiChatColor = true;
    private bool $ansiChatPrompt = false;
    private bool $chatInputChanged = false;
    private string $chatCodepage = 'CP1252';
    private array $chatSeenUsers = [];
    private int $chatNextPresence = 0;
    private string $initialApplication;
    private string $bulletinArea = '';
    private array $whitePagesResults = [];
    private ?array $draft = null;
    use CM_FIDO_Terminal_Guide_Session, CM_FIDO_Terminal_Security;

    private bool $expert = false;
    private int $userId = 0;
    private int $packetId = 0;
    private bool $terminalCaller = false;
    private bool $pendingCaller = false;
    private bool $fido = false;
    private bool $fidoLogin = false;
    private int $netmailBefore = PHP_INT_MAX;
    private ?array $netmailAuditMailbox = null;
    private string $fidoArea = '';
    private int $echoBefore = PHP_INT_MAX;
    private int $echoZone = -1;
    private string $echoAreaAfter = '';
    private int $queueAfter = 0;
    private string $callsign = '';
    private string $presenceId = '';
    private int $nextPresence = 0;
    private int $lastRecordedHeard = 0;
    private bool $awaitingIdentity;
    private bool $web = false;
    private string $identity = '';
    private $remote = null;
    private string $remoteInput = '';
    private string $remoteOutput = '';
    private bool $remoteConnected = false;
    private bool $remoteUnproto = false;
    private bool $remoteCr = false;
    private float $connectDeadline = 0;
    private int $remotePort = 1;
    private string $line = '';
    private bool $lineTooLong = false;
    private ?CM_FIDO_Winlink_Gateway $winlinkGateway = null;
    private bool $afterCr = false;
    private int $telnetState = 0;
    private int $negotiation = 0;
    private bool $telnetEcho = false;
    private bool $terminalTypeRequested = false;
    private string $charsetState = '';
    private ?string $terminalType = null;
    private string $telnetSubnegotiation = '';
    private string $displayTransport;
    private string $display = 'ASCII';
    private int $columns = 80;
    private int $rows = 25;
    private bool $naws = false;
    private bool $loginWindowKnown = false;
    private bool $terminalTypeDeclined = false;
    private float $ansiLoginUntil = 0.0;
    private bool $ansiLoginActive = false;
    private bool $binaryOutput = false;
    private bool $binaryInput = false;
    private string $displayEscape = '';
    private float $displayShortcutUntil = 0.0;
    private bool $menuMode = true;
    private bool $doorsMenu = false;
    private bool $filesMenu = false;
    private bool $screenArtworkActive = false;
    private int $fileArea = 0;
    private int $filePage = 1;
    private string $fileSort = 'date_desc';
    private bool $fileListOpen = false;
    private string $fileSearch = '';
    private string $fileSince = '';
    private bool $moreFiles = false;
    private ?array $fileVisit = null;
    private bool $fileNew = false;
    private array $fileBatch = [];
    private ?array $fileUpload = null;
    private string $batchFailure = '';
    private array $doorsShown = [];
    private string $doorDriver = 'usurper';
    private string $doorEncoding = 'CP437';
    private string $doorInputTail = '';
    private string $doorOutputTail = '';
    private ?CM_FIDO_Terminal_Door $door = null;
    private string $browserDoorId = '';
    private bool $browserGeneralDoor = false;
    private CM_FIDO_Terminal_Download|CM_FIDO_Terminal_Upload|CM_FIDO_Terminal_Zmodem_Upload|CM_FIDO_Terminal_Yapp|null $download = null;
    private ?Closure $downloadConfirmed = null;
    private bool $doorAfterLaunch = false;
    private float $doorShortcutUntil = 0.0;
    private bool $doorOutputCr = false;
    private string $doorPlainEscape = '';
    private bool $doorPlainRedraw = false;
    private string $doorPromptTail = '';
    private bool $doorEcho = false;
    private int $doorEchoColumns = 0;
    private int $doorInputEscape = 0;
    private bool $doorInputCr = false;
    private int $nextDoorAccessCheck = 0;
    private array $menu = [];
    private string $activeTreeTitle = '';
    private array $treePath = [];
    private array $treeEntries = [];
    private bool $treeVisible = false;
    private bool $treeAction = false;
    private array $terminalColors;
    private string $areaMenuTitle = '';
    private string $areaScreen = '';
    private array $screenIdentity = [];
    private bool $areaCounts = false;
    private string $bulletinAreaAfter = '';
    private int $menuIndex = 0;
    private array $displayLines = [];
    private int $displayOffset = 0;
    private bool $displayUnverified = false;

    public function __construct(array $station, bool $telnet = true, string $endpoint = '', bool $packet = false, bool $bpqTerm = false, string $initialApplication = '', int $webUserId = 0, string $displayTransport = '')
    {
        $this->station = $station;
        $this->terminalColors = CM_FIDO_Terminal_Colors::normalize((array) ($station['terminal_colors'] ?? []));
        $this->initialApplication = $initialApplication;
        $this->telnet = $telnet;
        $this->packet = $packet;
        $this->bpqTerm = $bpqTerm;
        $this->endpoint = $endpoint;
        $this->displayTransport = !$packet && !$bpqTerm ? $displayTransport : '';
        if (in_array($this->displayTransport, ['ssh', 'web'], true)) {
            $this->display = 'UTF8';
        }
        $this->lastInput = time();
        if ($webUserId > 0) {
            $this->web = true;
            $this->awaitingIdentity = false;
            if (!CM_FIDO_Web_Terminal::callerCanConnect($webUserId)) {
                $this->closing = true;
                return;
            }
            $this->userId = $webUserId;
            if (class_exists(CM_FIDO_Accounts::class) && ($native=CM_FIDO_Accounts::native($webUserId))) {
                $identity=CM_FIDO_BPQ_Import::identity_by_id($native);
                $this->packetId=$native;
                $this->userId=0;
                $this->terminalCaller=CM_FIDO_Terminal_Callers::active($identity);
                $this->callsign=(string)$identity->callsign;
                $this->greet();
                return;
            }
            $identity = CM_FIDO_Terminal_Callers::forWordPress($webUserId);
            if (!$identity && class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::webAccess($webUserId)==='new') {
                $identity=CM_FIDO_Terminal_Callers::connectWordPress($webUserId);
                if (!$identity) { $this->closing=true; return; }
            }
            if (CM_FIDO_Terminal_Callers::active($identity)) {
                $this->terminalCaller = true;
                $this->packetId = (int) $identity->id;
                $this->refreshCallerAccess();
            } else {
                $profile = CM_FIDO_Packet_Users::terminal_profile($webUserId);
                $this->callsign = (string) ($profile->callsign ?? '');
                $this->expert = !empty($profile->expert);
            }
            $this->greet();
            return;
        }
        $this->awaitingIdentity = !$telnet && !$packet && !$bpqTerm;
        if ($telnet || $packet || $bpqTerm) {
            if ($telnet) {
                // WILL SUPPRESS-GO-AHEAD, WILL ECHO, DO TERMINAL-TYPE.
                $this->output = "\xFF\xFB\x03\xFF\xFB\x01\xFF\xFD\x18";
                if ($this->displayTransport === 'telnet') {
                    $this->output .= "\xFF\xFD\x1F\xFF\xFB\x00\xFF\xFD\x00";
                }
            }
            $this->loginStage = 'username';
            if (!$bpqTerm) {
                if ($this->displayTransport === 'telnet' && CM_FIDO_Terminal_Screens::enabled() && !empty($this->station['ansi_login'])) {
                    $this->ansiLoginUntil = microtime(true) + 1.0;
                } else {
                    $this->plainLoginPrompt();
                }
            }
        }
    }

    private function terminalApplicationsOffered(): bool
    {
        return class_exists('CM_FIDO_Terminal_Callers') && CM_FIDO_Terminal_Callers::enabled();
    }

    private function plainLoginPrompt(): void
    {
        if ($this->displayTransport==='telnet' && class_exists(CM_FIDO_Accounts::class)) {
            $this->printLine('FORGOT sends a recovery code. RESET uses a code.');
        }
        if ($this->terminalApplicationsOffered()) {
            $this->printLine('First time here? Enter NEW at the login prompt.');
        }
        $this->output .= 'Login: ';
    }

    private function settleAnsiLogin(bool $inputArrived = false): void
    {
        if ($this->ansiLoginUntil === 0.0) {
            return;
        }
        $display = $this->detectedTelnetDisplay();
        $compatible = $display === 'UTF8' || ($display === 'CP437' && $this->binaryInput && $this->binaryOutput);
        $finished = ($compatible && $this->loginWindowKnown)
            || ($this->terminalType !== null && $display === 'ASCII') || $this->terminalTypeDeclined
            || $inputArrived || microtime(true) >= $this->ansiLoginUntil;
        if (!$finished) {
            return;
        }
        $this->ansiLoginUntil = 0.0;
        if (!$compatible || !$this->loginScreenFits()) {
            $this->plainLoginPrompt();
            return;
        }
        $this->display = $display;
        $this->ansiLoginActive = true;
        $this->drawAnsiLogin();
    }

    private function loginScreenFits(): bool
    {
        return $this->columns >= CM_FIDO_Telnet_Login_Screen::COLUMNS
            && $this->rows >= CM_FIDO_Telnet_Login_Screen::ROWS;
    }

    private function drawAnsiLogin(bool $failed = false, string $notice = ''): void
    {
        $screen = $this->station['ansi_login'];
        $art = $this->screenText($screen['artwork']);
        $art = $this->display === 'UTF8' ? self::convertDisplayText($art, 'CP437', 'UTF-8') : $art;
        $this->output .= "\x1b[0m\x1b[2J\x1b[H" . str_replace(["\n", "\xff"], ["\r\n", "\xff\xff"], $art) . "\x1b[0m";
        if ($notice !== '') {
            // Use the recovery hint row and work upwards for multi-line validation errors.
            $rows = array_column($screen['positions'], 'row');
            $row = CM_FIDO_Telnet_Login_Screen::ROWS;
            foreach (array_reverse(explode("\n", wordwrap($notice, CM_FIDO_Telnet_Login_Screen::COLUMNS - 1))) as $message) {
                while (in_array($row, $rows, true)) {
                    --$row;
                }
                if ($row < 1) break;
                $this->output .= sprintf("\x1b[%d;1H\x1b[K%s", $row--, $message);
            }
        } elseif ($failed || ($this->displayTransport==='telnet' && class_exists(CM_FIDO_Accounts::class))) {
            $rows = array_column($screen['positions'], 'row');
            for ($row = CM_FIDO_Telnet_Login_Screen::ROWS; in_array($row, $rows, true); $row--) {
                // Put failure feedback on the lowest row unused by prompts.
            }
            $this->output .= "\x1b[" . $row . ';1H' . "\x1b[K".($failed?'Login incorrect. ':'');
            if (class_exists(CM_FIDO_Accounts::class)) $this->output.='FORGOT sends a code. RESET uses a code.';
        }
        if ($this->terminalApplicationsOffered()) {
            $this->drawAnsiLoginPrompt('new');
        }
        $this->drawAnsiLoginPrompt('login');
    }

    private function drawAnsiLoginPrompt(string $field): void
    {
        $position = $this->station['ansi_login']['positions'][$field];
        $label = ['login' => 'Login: ', 'password' => 'Password: ', 'new' => 'Use NEW for a new user.'][$field];
        $this->output .= sprintf("\x1b[%d;%dH\x1b[K%s", $position['row'], $position['column'], $label);
        if ($field !== 'login') {
            return;
        }
        $available = CM_FIDO_Telnet_Login_Screen::COLUMNS - $position['column'] - strlen($label);
        $line = $this->line;
        if ($this->display === 'UTF8') {
            $line = wp_check_invalid_utf8($line, true);
            if (function_exists('mb_strimwidth')) {
                $line = mb_strimwidth($line, 0, $available, '', 'UTF-8');
            } else {
                preg_match_all('/\X/u', $line, $characters);
                $line = implode('', array_slice($characters[0] ?? [], 0, $available));
            }
        } else {
            $line = str_replace("\xff", "\xff\xff", substr($line, 0, $available));
        }
        $this->output .= $line;
    }

    private function leaveAnsiLogin(): void
    {
        if ($this->ansiLoginActive) {
            $this->ansiLoginActive = false;
            $this->output .= "\x1b[0m\x1b[2J\x1b[H";
        }
    }

    private function screenValues(): array
    {
        $general = CM_FIDO_Terminal_Screens::general();
        $node = explode(':', (string) $this->station['node'], 2);
        if (!$this->screenIdentity && ($this->userId > 0 || $this->packetId > 0)) {
            $wp = $this->userId > 0 && function_exists('get_userdata') ? get_userdata($this->userId) : null;
            $identity = $this->packetId > 0 && class_exists('CM_FIDO_BPQ_Import') ? CM_FIDO_BPQ_Import::identity_by_id($this->packetId) : null;
            $profile = $this->userId > 0 && class_exists('CM_FIDO_Packet_Users') ? $this->packetProfile() : null;
            $first = trim((string) ($wp->first_name ?? ''));
            if ($first === '') {
                $full = trim((string) (($identity->full_name ?? '') ?: ($profile->full_name ?? '')));
                $first = (string) (preg_split('/\s+/u', $full)[0] ?? '');
            }
            $username = (string) ($wp->user_login ?? $identity->caller_login ?? '');
            $call = $this->pendingCaller ? '' : $this->callsign;
            $this->screenIdentity = ['FIRST_NAME' => $first, 'CALLSIGN' => $call, 'USERNAME' => $username,
                'CALLER_NAME' => $first ?: ($call ?: ($username ?: 'Guest'))];
        }
        return $this->screenIdentity + [
            'LAST_CALL' => $this->guideLast, 'SESSION_TIME' => gmdate('H:i').' UTC',
            'ACCESS_LEVEL' => $this->pendingCaller ? 'Pending' : ($this->userId || $this->packetId ? 'Caller' : 'Guest'),
            'CALLER_NAME' => 'Guest', 'FIRST_NAME' => '', 'CALLSIGN' => '', 'USERNAME' => '',
            'BBS_NAME' => (string) (($general['bbs_name'] ?? '') ?: $this->station['bbs']),
            'NODE_CALL' => (string) end($node), 'NODE_ALIAS' => count($node) === 2 ? $node[0] : '',
            'BBS_CALL' => (string) $this->station['bbs'], 'SYSOP_NAME' => (string) ($general['sysop_name'] ?? ''),
            'QTH' => implode(', ', array_filter([(string) ($general['location_city'] ?? ''), (string) ($general['location_state'] ?? '')])),
            'FIDONET_ADDRESS' => (string) ($general['primary_aka'] ?? ''), 'VERSION' => (string) ($this->station['version'] ?? ''),
        ];
    }

    private function screenText(string $text): string
    {
        return CM_FIDO_Terminal_Screens::substitute($text, $this->screenValues());
    }

    private function screenSettings(string $screen): array
    {
        $settings = CM_FIDO_Terminal_Screens::settings($screen);
        if (!$settings['enabled'] || (!$this->menuEnabled() && !$settings['native'])
            || ($this->menuEnabled() && !CM_FIDO_Terminal_Screens::enabled())) {
            $settings['entries'] = [];
            $settings['artwork'] = $settings['text'] = '';
            $settings['title'] = CM_FIDO_Terminal_Screens::registry()[$screen] ?? $screen;
            $settings['custom'] = false;
        } elseif ($this->menuEnabled()) {
            $settings = CM_FIDO_Terminal_Screens::graphical($screen, $settings);
        }
        return $settings;
    }

    private function hasCustomScreen(string $screen): bool
    {
        return !empty($this->screenSettings($screen)['custom']);
    }

    private function graphicalScreen(string $screen): bool
    {
        return $this->menuEnabled() && CM_FIDO_Terminal_Screens::enabled()
            && !empty(CM_FIDO_Terminal_Screens::settings($screen)['enabled']);
    }

    private function bundledScreenFits(string $screen): bool
    {
        return $this->graphicalScreen($screen) && $this->columns >= 80 && $this->rows >= 25 && !$this->splitMonitor();
    }

    private function greet(): void
    {
        $this->loadDisplayPreference();
        $this->recordPort2Heard();
        if ($this->interactiveGuide()) {
            $this->guideWelcome();
            if ($this->expert) {
                $this->prompt();
                return;
            }
        }
        if ($this->ansiDisplay()) {
            $this->displayHeading($this->screenText('{BBS_NAME}'));
        }
        $this->printLine($this->station['node'] . ' packet node');
        if ($this->userId > 0 || $this->packetId > 0) {
            $this->printLine($this->screenText('Welcome, {CALLER_NAME}!'));
        }
        if ($this->station['welcome'] !== '') {
            $this->printLine($this->station['welcome']);
        }
        if ($this->displayTransport !== '') {
            $this->printLine('DISPLAY ANSI / UTF8 / TEXT. MENU opens the menu. MENU OFF uses commands.');
        }
        $this->printLine($this->userId > 0 || $this->telnet || $this->packet || $this->bpqTerm ? 'Enter ? for node commands.' : 'Guest terminal. Enter ? for node commands.');
        $showMenu = $this->interactiveGuide() && ($this->userId || $this->packetId)
            ? $this->menuMode
            : (($this->menuMode && $this->treeRoot() !== '') || $this->hasCustomScreen('node') || $this->bundledScreenFits('node'));
        if (!$this->expert && !$this->fido && !$this->mail && $showMenu) {
            $this->showNodeScreen();
        }
        if ($this->interactiveGuide() && ($this->userId || $this->packetId)) {
            $mail=$this->pendingCaller?'':CM_FIDO_Caller_Notices::line($this->userId,$this->packetId,'terminal',true);
            $tour=$this->guideFirstCall && CM_FIDO_First_Login::terminalInvitation($this->userId,$this->packetId)
                ? 'New caller? GUIDE TOUR covers display, navigation, mail and station services.' : '';
            if (!$this->pendingCaller && class_exists(CM_FIDO_Accounts::class)
                && CM_FIDO_Accounts::account($this->packetId,$this->userId)?->status==='reserved') {
                $tour.=($tour!==''?"\n":'').'Optional web login - enter ACCOUNT VERIFY to get started.';
            }
            $this->guideLoginNotices($mail,$tour);
        }
        $this->prompt();
    }

    public function receive(string $bytes): void
    {
        if ($this->displayTransport === 'web' && preg_match('/^\x1b\[8;([0-9]{1,5});([0-9]{1,5})t$/D', $bytes, $size)) {
            $this->resizeDisplay((int) $size[2], (int) $size[1]);
            return;
        }
        $this->lastInput = time();
        if ($this->awaitingIdentity) {
            $this->identity .= $bytes;
            $end = strpos($this->identity, "\n");
            if ($end === false && strlen($this->identity) <= ($this->displayTransport === 'ssh' ? 43 : 24)) {
                return;
            }
            $id = $end === false ? '' : substr($this->identity, 0, $end);
            if ($this->displayTransport === 'ssh'
                && preg_match('/^((?:packet:)?[0-9]{1,18}) ([0-9]{1,5}) ([0-9]{1,5})( ASCII)?$/D', $id, $dimensions)) {
                $id = $dimensions[1];
                $this->telnetEcho = (int) $dimensions[2] > 0 || (int) $dimensions[3] > 0;
                if (isset($dimensions[4])) {
                    $this->terminalType = 'DUMB';
                }
                if (!$this->telnetEcho || isset($dimensions[4])) {
                    $this->display = 'ASCII';
                }
                $this->resizeDisplay((int) $dimensions[2], (int) $dimensions[3]);
            }
            if ($this->displayTransport === 'ssh' && preg_match('/^packet:([1-9][0-9]{0,17})$/D',$id,$match)) {
                $this->packetId = (int)$match[1];
                $identity = CM_FIDO_BPQ_Import::identity_by_id($this->packetId);
                if (!$identity || $identity->wordpress_user_id || !CM_FIDO_Terminal_Callers::verified(0,$this->packetId)) {
                    $this->closing = true;
                    return;
                }
                $this->terminalCaller = !empty($identity->caller_login);
                $this->callsign = (string)$identity->callsign;
                $this->expert = !empty($this->packetProfile()->expert);
                $id = '0';
            }
            if (!preg_match('/^[0-9]{1,18}$/D', $id)) {
                $this->closing = true;
                return;
            }
            $profile = CM_FIDO_Packet_Users::terminal_profile((int) $id);
            if (($profile || ($this->displayTransport==='ssh' && (int)$id)) && class_exists('CM_FIDO_Mail_Policy') && user_can((int)$id,'manage_options')
                && !CM_FIDO_Mail_Policy::allows('admin_ssh',(int)$id)) {
                $this->closing=true;
                return;
            }
            if (!$profile && $this->displayTransport==='ssh' && (int)$id && class_exists(CM_FIDO_Accounts::class)) {
                // Only the root-managed authorized key mapping supplies this WordPress ID.
                $identity=CM_FIDO_Terminal_Callers::connectWordPress((int)$id);
                if (!$identity) { $this->closing=true; return; }
                $this->terminalCaller=true;
                $this->packetId=(int)$identity->id;
                if (!$this->refreshCallerAccess()) return;
            }
            if ($profile) {
                $this->userId = (int) $id;
                $this->callsign = (string) $profile->callsign;
                $this->expert = !empty($profile->expert);
            }
            $bytes = substr($this->identity, $end + 1);
            $this->identity = '';
            $this->awaitingIdentity = false;
            $this->greet();
        }
        foreach (str_split($bytes) as $byte) {
            if ($this->closing || $this->mailJob !== null || !empty($this->securityForm['submitted'])) {
                return;
            }
            if ($this->download !== null) {
                if ($this->download instanceof CM_FIDO_Terminal_Yapp) {
                    if ($this->afterCr) {
                        $this->afterCr = false;
                        if ($byte === "\n" || $byte === "\0") {
                            continue;
                        }
                    }
                    $this->download->input($byte, hrtime(true) / 1e9);
                    $this->pumpDownload();
                    if ($this->download === null) {
                        return;
                    }
                    continue;
                }
                $literalIac = $this->telnetState === 1 && $byte === "\xff";
                $command = $this->consumeTelnet(ord($byte));
                if (!$this->binaryInput || !$this->binaryOutput) {
                    $this->download->cancel();
                } elseif (!$command || $literalIac) {
                    $this->download->input($byte, microtime(true));
                }
                $this->pumpDownload();
                if ($this->download === null) {
                    // Discard transfer trailer bytes from this socket read.
                    return;
                }
                continue;
            }
            if ($this->winlinkGateway !== null) {
                if ($this->afterCr) {
                    $this->afterCr = false;
                    if ($byte === "\n" || $byte === "\0") {
                        continue;
                    }
                }
                $literalIac = $this->telnetState === 1 && $byte === "\xff";
                if (!$this->consumeTelnet(ord($byte)) || $literalIac) {
                    try {
                        $this->winlinkGateway->input($byte);
                    } catch (RuntimeException $error) {
                        $this->closing = true;
                    }
                }
                continue;
            }
            $literalIac = $this->displayTransport === 'telnet' && $this->binaryInput
                && $this->telnetState === 1 && $byte === "\xff";
            if (!$this->telnet || !$this->consumeTelnet(ord($byte)) || $literalIac) {
                if ($this->door !== null) {
                    if ($byte === "\r" && $this->doorShortcutUntil > microtime(true)) {
                        $this->doorShortcutUntil = 0.0;
                        $this->doorAfterLaunch = true;
                        continue;
                    }
                    $skip = ($this->doorAfterLaunch || $this->doorShortcutUntil > microtime(true))
                        && ($byte === "\n" || $byte === "\0");
                    $this->doorAfterLaunch = false;
                    $this->doorShortcutUntil = 0.0;
                    if (!$skip) {
                        if ($this->doorDriver === 'usurper') {
                            $this->echoDoorInput($byte);
                        }
                        $this->relayDoorInput($byte);
                    }
                    continue;
                }
                $this->settleAnsiLogin(true);
                if (!$this->displayInput($byte)) {
                    $this->acceptCharacter($byte);
                }
            }
            if (strlen($this->output) > 65536) {
                $this->output = '';
                $this->printLine('Terminal output limit reached.');
                $this->closing = true;
            }
        }
        $this->settleAnsiLogin();
        $this->flushChatInput();
    }

    public function terminalType(): ?string
    {
        return $this->terminalType;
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
                    $this->telnetSubnegotiation = '';
                    $this->telnetState = 3;
                } elseif ($byte >= 251 && $byte <= 254) {
                    $this->telnetState = 2;
                    $this->negotiation = $byte;
                } else {
                    $this->telnetState = 0;
                    if ($this->download !== null && in_array($byte, [244, 245], true)) {
                        $this->download->cancel(); // IAC IP or AO.
                    } elseif ($this->door !== null) {
                        // Telnet commands are not door input or BBS menu actions.
                        // In particular, IP/BRK/AO must not interrupt the child.
                    } elseif ($byte === 245) { // IAC AO
                        $this->output = '';
                        $this->maskColumns = 0;
                        if ($this->loginStage === 'application') {
                            $this->applicationPrompt();
                        } elseif ($this->ansiLoginActive) {
                            $this->drawAnsiLoginPrompt($this->loginStage === 'password' ? 'password' : 'login');
                        } elseif ($this->loginStage !== '') {
                            if ($this->ansiLoginUntil === 0.0) {
                                $this->output .= $this->loginStage === 'password' ? 'Password: ' : 'Login: ';
                            }
                        } else {
                            $this->prompt();
                        }
                    }
                }
                break;
            case 2:
                if ($byte === 1 && $this->negotiation === 253) {
                    $this->telnetEcho = true;
                } elseif ($byte === 1 && $this->negotiation === 254 && $this->telnetEcho) {
                    $this->telnetEcho = false;
                    $this->output .= "\xFF\xFC\x01";
                } elseif ($this->winlinkGateway !== null && $byte === 0 && in_array($this->negotiation, [251, 253], true)) {
                    // Binary mode was offered in both directions when the CMS bridge opened.
                } elseif ($this->displayTransport === 'telnet' && $byte === 0) {
                    if (in_array($this->negotiation, [253, 254], true)) {
                        $this->binaryOutput = $this->negotiation === 253;
                    } else {
                        $this->binaryInput = $this->negotiation === 251;
                    }
                } elseif ($this->displayTransport === 'telnet' && $byte === 31
                    && in_array($this->negotiation, [251, 252], true)) {
                    $this->naws = $this->negotiation === 251;
                    $this->loginWindowKnown = !$this->naws;
                } elseif ($byte === 42 && $this->charsetState !== '' && in_array($this->negotiation, [253, 254], true)) {
                    if ($this->negotiation === 254) {
                        $this->charsetState = '';
                    } elseif ($this->charsetState === 'offered') {
                        $this->charsetState = 'requested';
                        $this->output .= "\xFF\xFA\x2A\x01;UTF-8\xFF\xF0";
                    }
                } elseif ($this->negotiation === 253 && $byte !== 3) {
                    $this->output .= "\xFF\xFC" . chr($byte);
                } elseif ($this->negotiation === 251 && $byte === 24) {
                    if (!$this->terminalTypeRequested && $this->terminalType === null) {
                        $this->terminalTypeRequested = true;
                        $this->output .= "\xFF\xFA\x18\x01\xFF\xF0"; // TERMINAL-TYPE SEND.
                    }
                } elseif ($this->negotiation === 252 && $byte === 24) {
                    $this->terminalTypeRequested = false;
                    $this->terminalTypeDeclined = true;
                } elseif ($this->negotiation === 251) {
                    $this->output .= "\xFF\xFE" . chr($byte);
                }
                $this->telnetState = 0;
                break;
            case 3:
                if ($byte === 255) {
                    $this->telnetState = 4;
                } elseif (strlen($this->telnetSubnegotiation) < 43) {
                    $this->telnetSubnegotiation .= chr($byte);
                }
                break;
            case 4:
                if ($byte === 240) {
                    $this->telnetState = 0;
                    if ($this->terminalTypeRequested && substr($this->telnetSubnegotiation, 0, 2) === "\x18\x00") {
                        $this->terminalTypeRequested = false;
                        $type = substr($this->telnetSubnegotiation, 2);
                        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,39}$/D', $type)) {
                            $this->terminalType = $type;
                            // RFC 2066 only where ANSI is known but the encoding is unclear.
                            if ($this->displayTransport === 'telnet' && $this->loginStage === 'username'
                                && preg_match('/^(?:VT100|VT102|SCREEN|TMUX|LINUX|RXVT)(?:-|$)/iD', $type)
                                && $this->detectedTelnetDisplay() === 'ASCII') {
                                $this->charsetState = 'offered';
                                $this->output .= "\xFF\xFB\x2A";
                            }
                        }
                    }
                    if ($this->charsetState === 'requested' && str_starts_with($this->telnetSubnegotiation, "\x2A")) {
                        $this->charsetState = strtoupper($this->telnetSubnegotiation) === "\x2A\x02UTF-8" ? 'utf8' : '';
                    }
                    if ($this->naws && strlen($this->telnetSubnegotiation) === 5 && $this->telnetSubnegotiation[0] === "\x1f") {
                        $size = unpack('ncolumns/nrows', substr($this->telnetSubnegotiation, 1));
                        $this->resizeDisplay($size['columns'], $size['rows']);
                        $this->loginWindowKnown = true;
                        if ($this->ansiLoginActive && !$this->loginScreenFits()) {
                            $this->leaveAnsiLogin();
                            if ($this->loginStage === 'password') {
                                $this->maskColumns = 0;
                                $this->output .= 'Password: ';
                            } else {
                                $this->plainLoginPrompt();
                            }
                        }
                    }
                    $this->telnetSubnegotiation = '';
                } else {
                    // Escaped IAC or malformed data makes this reply unsuitable as a name.
                    if (strlen($this->telnetSubnegotiation) < 43) {
                        $this->telnetSubnegotiation .= "\xFF";
                    }
                    $this->telnetState = 3;
                }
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
        if ($byte === "\x1A" && $this->remoteUnproto) {
            $this->line = '';
            $this->lineTooLong = false;
            $this->dispatch('/EX');
            return;
        }
        if ($byte === "\x1A" && ($this->draft['stage'] ?? '') === 'body') {
            if ($this->lineTooLong) {
                $this->printLine('Line too long. Enter it again before sending.');
            } else {
                if ($this->line !== '') {
                    if (!$this->appendDraftLine($this->line)) {
                        $this->line = '';
                        return;
                    }
                }
                $this->composeInput('/EX');
            }
            $this->line = '';
            $this->lineTooLong = false;
            return;
        }
        $mask = $this->telnetEcho && !$this->packet && !$this->bpqTerm && !$this->web && $this->passwordEntry();
        $echo = $this->telnetEcho && !$this->secretInput();
        if ($byte === "\r" || $byte === "\n") {
            $this->afterCr = $byte === "\r";
            if ($mask) {
                $this->passwordFeedback(true);
            }
            $this->maskColumns = 0;
            $this->flushChatInput();
            $this->ansiChatPrompt = false;
            if ($this->telnet && !$this->ansiLoginActive) {
                $this->output .= "\r\n";
            } elseif ($this->displayTransport === 'ssh' && $this->telnetEcho) {
                $this->output .= "\n";
            }
            if (!is_resource($this->remote) && $this->effectiveDisplay() === 'CP437' && preg_match('/[\x80-\xff]/', $this->line)) {
                $this->line = self::convertDisplayText($this->line, 'CP437', 'UTF-8');
            }
            if ($this->loginStage==='security') {
                $this->securityInput($this->line);
            } elseif (str_starts_with($this->loginStage, 'change-')) {
                $this->passwordInput($this->lineTooLong ? '' : $this->line);
            } elseif ($this->lineTooLong) {
                if ($this->loginStage === 'application') {
                    $this->printLine('Entry too long. Try again.');
                    $this->applicationPrompt();
                } elseif ($this->loginStage !== '') {
                    $this->loginFailed();
                } elseif ($this->draft !== null) {
                    $this->printLine('Line too long. Enter it again.');
                    $this->composePrompt();
                } else {
                    $this->printLine('Command too long.');
                    $this->prompt();
                }
            } elseif ($this->loginStage !== '') {
                $this->loginInput($this->line);
            } elseif ($this->bpqTerm && strncmp($this->line, str_repeat('\\', 4), 4) === 0) {
                $this->configureTrace(substr($this->line, 4));
            } elseif ($this->draft !== null) {
                $this->composeInput($this->line);
            } else {
                $line = $this->line;
                if ($this->ansiDisplay()) {
                    $this->line = '';
                }
                $this->dispatch($line);
            }
            $this->line = '';
            $this->lineTooLong = false;
        } elseif ($byte === "\x08" || $byte === "\x7F") {
            if ($this->line !== '') {
                $this->line = $this->effectiveDisplay() === 'UTF8'
                    ? (preg_replace('/\X$/u', '', $this->line) ?? substr($this->line, 0, -1))
                    : substr($this->line, 0, -1);
                if ($mask) {
                    $this->passwordFeedback();
                } elseif ($echo) {
                    if ($this->ansiChat()) {
                        $this->chatInputChanged = true;
                    } elseif ($this->ansiLoginActive) {
                        $this->drawAnsiLoginPrompt('login');
                    } else {
                        $this->output .= "\x08 \x08";
                    }
                }
            }
        } elseif (ord($byte) >= 32 && (ord($byte) <= 126 || (($this->loginStage !== '' || $this->draft !== null || $this->chatSession !== '') && ord($byte) >= 128)) && !$this->lineTooLong) {
            if (strlen($this->line) >= 512) {
                $this->lineTooLong = true;
            } else {
                $this->line .= $byte;
                if ($mask) {
                    $this->passwordFeedback();
                } elseif ($echo) {
                    if ($this->ansiChat()) {
                        $this->chatInputChanged = true;
                    } elseif ($this->ansiLoginActive) {
                        $this->drawAnsiLoginPrompt('login');
                    } else {
                        $this->output .= $this->binaryOutput && $byte === "\xff" ? "\xff\xff" : $byte;
                    }
                }
            }
        }
    }

    private function passwordInput(string $line): void
    {
        $notice = 'Password change cancelled.';
        if ($line !== '' && strcasecmp($line, '/ABORT') !== 0) {
            if ($this->loginStage === 'change-current') {
                $this->oldPassword = $line;
                $this->loginStage = 'change-new';
                $this->output .= CM_FIDO_Terminal_Callers::passwordLabel() . ': ';
                return;
            }
            if ($this->loginStage === 'change-new') {
                $this->newPassword = $line;
                $this->loginStage = 'change-confirm';
                $this->output .= 'Confirm new password: ';
                return;
            }
            $notice = CM_FIDO_Terminal_Callers::passwordError($this->newPassword, $line);
            if ($notice === '') {
                $notice = CM_FIDO_Terminal_Callers::changePassword($this->packetId, $this->oldPassword, $line)
                    ? 'Terminal password changed.'
                    : 'Password unchanged. Check your current password or contact the sysop.';
            }
        }
        $this->oldPassword = $this->newPassword = $this->loginStage = '';
        $this->printLine($notice);
        $this->prompt();
    }

    private function loginInput(string $line): void
    {
        if ($this->loginStage === 'application') {
            $this->applicationInput($line);
            return;
        }
        if ($this->loginStage === 'bpq-marker') {
            if (strcasecmp($line, 'BPQTermTCP') !== 0) {
                $this->printLine('Expected BPQTermTCP sign-on.');
                $this->closing = true;
                return;
            }
            $this->loginStage = '';
            $this->printLine('Connected to TelnetServer');
            $this->greet();
            return;
        }
        if ($this->loginStage === 'username') {
            if ($this->displayTransport==='telnet' && !$this->packetId && !$this->userId && class_exists(CM_FIDO_Accounts::class)
                && (in_array(strtoupper(trim($line)),['/FORGOT','/RESET'],true)
                    || (in_array(strtoupper(trim($line)),['FORGOT','RESET'],true)
                    && !CM_FIDO_Terminal_Callers::byLogin(trim($line)) && !get_user_by('login',trim($line)) && !CM_FIDO_BPQ_Import::find_identity($line)))) {
                $this->restoreRecoveryLogin = $this->ansiLoginActive;
                $this->leaveAnsiLogin();
                $this->beginSecurity(strtoupper(ltrim(trim($line),'/'))==='FORGOT'?'send':'reset');
                return;
            }
            if (!$this->bpqTerm && strcasecmp(trim($line), 'NEW') === 0
                && class_exists('CM_FIDO_Terminal_Callers') && CM_FIDO_Terminal_Callers::enabled()) {
                if ($this->telnet && !$this->packet) {
                    $this->leaveAnsiLogin();
                    $this->loginStage = 'application';
                    $this->application = [];
                    $this->applicationField = array_key_first(CM_FIDO_Terminal_Callers::applicationFields());
                    $this->printLine('New terminal account. Enter /ABORT to cancel.');
                    $this->applicationPrompt();
                } else {
                    $this->printLine('Apply for a terminal account at: ' . CM_FIDO_Terminal_Callers::url());
                    $this->output .= 'Login: ';
                }
                return;
            }
            $this->loginName = trim($line);
            $this->loginStage = 'password';
            if ($this->ansiLoginActive) {
                $this->drawAnsiLoginPrompt('password');
            } elseif (!$this->bpqTerm) {
                $this->output .= 'Password: ';
            }
            return;
        }
        try {
            $account = CM_FIDO_Packet_Terminal_Auth::authenticate($this->loginName, $line, $this->endpoint, !$this->packet && !$this->bpqTerm);
            $transport = $this->bpqTerm ? 'bpq' : ($this->packet ? 'packet' : ($this->displayTransport==='ssh'?'ssh':'telnet'));
            if ($account && class_exists('CM_FIDO_Mail_Policy') && $account['user_id'] && user_can($account['user_id'],'manage_options')
                && !CM_FIDO_Mail_Policy::allows('admin_'.$transport,$account['user_id'])) $account=null;
        } catch (Throwable $error) {
            // A credential or WordPress authentication error stays inside the login flow.
            $account = null;
        }
        if (!$account) {
            $this->loginFailed();
            return;
        }
        $this->leaveAnsiLogin();
        $this->loginName = $this->loginStage = '';
        $this->userId = $account['user_id'];
        $this->packetId = $account['packet_id'];
        $this->terminalCaller = !empty($account['terminal_caller']);
        $this->callsign = $account['callsign'];
        $this->expert = $account['expert'];
        if ($this->terminalCaller && !$this->refreshCallerAccess()) {
            return;
        }
        if ($this->bpqTerm) {
            $this->loginStage = 'bpq-marker';
            return;
        }
        if (!$this->telnet) {
            $this->printLine('');
        }
        if ($this->initialApplication !== '' || $this->fidoLogin) {
            // Direct application logins skip greet(), so load saved caller preferences here.
            $this->loadDisplayPreference();
        }
        if ($this->initialApplication !== '') {
            $application = $this->initialApplication;
            $this->initialApplication = '';
            $this->dispatchNode($application, '');
            if (!$this->closing) {
                $this->prompt();
            }
        } elseif ($this->fidoLogin) {
            $this->fidoLogin = false;
            $this->openFido();
            $this->prompt();
        } else {
            $this->greet();
        }
    }

    private function applicationPrompt(): void
    {
        $label = $this->applicationField === 'confirm' ? 'Confirm password'
            : CM_FIDO_Terminal_Callers::applicationFields()[$this->applicationField];
        $this->output .= $label . ': ';
    }

    private function applicationInput(string $line): void
    {
        if (strcasecmp(trim($line), '/ABORT') === 0) {
            $this->endApplication('Application cancelled.');
            return;
        }
        if ($this->applicationField === 'confirm') {
            if (!hash_equals($this->application['password'], $line)) {
                unset($this->application['password']);
                $this->applicationField = 'password';
                $this->printLine('Passwords did not match. Enter a new password.');
                $this->applicationPrompt();
                return;
            }
            $notice = CM_FIDO_Terminal_Callers::submitApplication($this->application, $this->endpoint);
            $this->endApplication($notice !== '' ? $notice : "Application saved. Sign in with your new username and password.\n"
                . 'Pending approval: read enabled areas and your own mail. Use SP SYSOP to contact the sysop.'
                . (class_exists(CM_FIDO_Accounts::class) ? "\nSign in and enter ACCOUNT CODES to save emergency recovery codes." : ''));
            return;
        }
        $field = $this->applicationField;
        $value = CM_FIDO_Terminal_Callers::applicationField($field, $line);
        if ($value === null) {
            $this->printLine($field === 'password'
                ? CM_FIDO_Terminal_Callers::passwordError($line)
                : 'Invalid entry. Try again.');
        } else {
            $this->application[$field] = $value;
            $fields = array_keys(CM_FIDO_Terminal_Callers::applicationFields());
            $this->applicationField = $fields[count($this->application)] ?? 'confirm';
        }
        $this->applicationPrompt();
    }

    private function endApplication(string $notice): void
    {
        $this->application = [];
        $this->applicationField = '';
        $this->loginStage = 'username';
        $this->printLine($notice);
        $this->output .= 'Login: ';
    }

    private function loginFailed(): void
    {
        $this->loginName = '';
        if ($this->ansiLoginActive) {
            if (++$this->loginFailures < 3) {
                $this->loginStage = 'username';
                $this->line = '';
                $this->drawAnsiLogin(true);
                return;
            }
            $this->leaveAnsiLogin();
            $this->printLine('Login incorrect.');
            $this->closing = true;
            return;
        }
        $this->printLine($this->telnet ? 'Login incorrect.' : "\nLogin incorrect.");
        if ($this->bpqTerm || ++$this->loginFailures >= 3) {
            $this->closing = true;
        } else {
            $this->loginStage = 'username';
            $this->output .= 'Login: ';
        }
    }

    private function dispatch(string $line): void
    {
        if ($this->terminalCaller && !$this->refreshCallerAccess()) {
            return;
        }
        if ($this->js8Console !== null) {
            $this->dispatchJs8Console(trim($line));
            return;
        }
        if ($this->chatSession !== '') {
            $this->dispatchChat($line);
            if (!$this->closing) {
                if ($this->chatSession === '' && $this->automaticMenuEnabled()) {
                    $this->openMenu(true);
                }
                $this->prompt();
            }
            return;
        }
        if (is_resource($this->remote)) {
            $exit = strtoupper(trim($line));
            if ($exit === '/DISCONNECT' || ($this->remoteUnproto && $exit === '/EX')) {
                $message = $this->remoteUnproto ? 'Left UNPROTO.' : 'Disconnected.';
                $this->closeRemote();
                $this->printLine($message);
                $this->prompt();
            } elseif (!$this->remoteConnected) {
                $this->printLine('Connecting. Use /DISCONNECT to cancel.');
            } elseif (strlen($this->remoteOutput) < 8192) {
                $this->remoteOutput .= $line . "\r";
            } else {
                $this->printLine('Port ' . $this->remotePort . ' output is busy.');
            }
            return;
        }
        [$word, $argument] = array_pad(preg_split('/ +/', trim($line), 2), 2, '');
        $argument = trim($argument);
        $command = strtoupper($word);
        if ($command === 'BACK' && $argument === '' && $this->areaMenuTitle !== ''
            && !$this->filesMenu && !$this->doorsMenu && !$this->mail && !$this->fido && $this->menuBackAvailable()) {
            $this->menuBack();
            return;
        }
        if ($command === 'BACK' && $this->builtInGuide && $argument === '' && ($this->mail || $this->fido)
            && !$this->guideForm && !$this->filesMenu && !$this->doorsMenu) {
            $this->dispatch('NODE');
            return;
        }
        if ($this->reader !== null && $command === 'FIND' && $this->reader['message'] === null && !$this->guideForm) {
            $this->findReaderHeader($argument);
            return;
        }
        if ($this->guideForm || ($this->interactiveGuide()
            && (($command === 'GUIDE' && !$this->filesMenu && !$this->doorsMenu) || ($command === 'MENU' && strtoupper($argument) === 'ROOT')
                || ($command === 'MAIN' && $argument === '') || ($command === 'SYSOP' && strtoupper($argument) === 'MENU')))) {
            if ($this->guideInput($line, $command, $argument)) { return; }
        }
        if (!$this->mail && !$this->fido && !$this->filesMenu && !$this->doorsMenu && !$this->treeAction
            && $this->customMenuInput($command, $argument)) {
            return;
        }
        if ($command === 'MON' && !$this->pendingCaller) {
            $this->configureTextMonitor($argument);
            if (!$this->doorsMenu) {
                $this->prompt();
            } else {
                $this->output .= 'DOORS> ';
            }
            return;
        }
        if ($command === 'CLR' && $argument === '') {
            $this->clearTerminalScreen();
            return;
        }
        if ($argument === '' && $this->menuEnabled() && $this->areaMenuTitle === ''
            && ctype_digit($command) && isset($this->menu[(int) $command - 1])) {
            $this->activateScreenEntry($this->menu[(int) $command - 1][1]);
            return;
        }
        if ($argument === '' && $this->menuEnabled() && strlen($command) === 1) {
            foreach ($this->menu as $entry) {
                if (!$this->areaCounts && isset($entry[2]) && $entry[2] === $command) {
                    $this->menu = [];
                    $this->activateScreenEntry($entry[1]);
                    return;
                }
            }
        }
        if ($this->treeVisible && !in_array($command, ['DISPLAY', 'CLR'], true)) {
            $this->treeVisible = false;
            $this->menu = [];
        }
        if ($command === 'DISPLAY' && $this->displayTransport !== '') {
            $this->changeDisplay($argument);
            return;
        }
        $this->leaveScreenArtwork();
        if ($this->filesMenu) {
            $this->menu = [];
            $this->areaMenuTitle = '';
            $this->areaCounts = false;
            if ($argument === '' && ($shortcut = $this->screenShortcut('files', $command)) !== null) {
                $this->activateScreenEntry($shortcut);
                return;
            }
            $this->dispatchFiles($command, $argument);
            return;
        }
        if (!$this->treeAction && !$this->mail && !$this->fido && !$this->doorsMenu && $argument === ''
            && ($shortcut = $this->screenShortcut('node', $command)) !== null) {
            [$command, $argument] = array_pad(explode(' ', $shortcut, 2), 2, '');
        }
        if (!$this->doorsMenu && $command === 'MENU' && $argument === '' && !$this->ansiDisplay()
            && ($this->displayTransport !== '' || (!$this->mail && !$this->fido))) {
            $this->chooseMenus(true);
            $this->showNativeMenu();
            $this->prompt();
            return;
        }
        if ($command === 'FILES' && $argument === '' && ($fileCaller = $this->fileCaller()) && !$this->doorsMenu
            && $this->draft === null && $this->loginStage === '') {
            $this->filesMenu = true;
            $this->fileListOpen = false;
            $this->fileSort = 'date_desc';
            $this->fileArea = 0;
            $this->filePage = 1;
            $this->fileSearch = $this->fileSince = '';
            $this->moreFiles = false;
            $this->fileVisit = CM_FIDO_Files::begin_visit($fileCaller);
            $this->fileNew = false;
            $this->fileBatch = [];
            $this->reader = null;
            $this->menu = $this->displayLines = [];
            $this->areaMenuTitle = '';
            $this->areaCounts = false;
            $this->showFilesScreen();
            $this->prompt();
            return;
        }
        // Packet, BPQ and the Doors prompt bypass the interactive manual below.
        if (($this->displayTransport === '' || $this->doorsMenu) && !$this->mail && !$this->fido && $command === 'HELP'
            && preg_match('/^GAME(?: +[A-Z0-9-]+)?(?: +[0-9]+)?$/iD', $argument) && class_exists('CM_FIDO_Help_Registry')) {
            $this->printLine(CM_FIDO_Help_Registry::terminal($argument, false));
            $this->prompt();
            return;
        }
        if (!$this->mail && !$this->fido && $command === 'GAME') {
            if ($argument === '') {
                if ($this->canUseDoors()) {
                    $this->doorsMenu = true;
                    $this->showDoors(true);
                } else {
                    $this->printLine($this->fleetPlayer() !== null
                        ? 'Available games: Signal Fleet - GAME FLEET'
                        : 'No games available for this account and connection.');
                    $this->prompt();
                }
                return;
            }
            $name = strtoupper(explode(' ', $argument, 2)[0]);
            if (class_exists('CM_FIDO_Door_Settings') && !CM_FIDO_Door_Settings::fleetCommand($name)) {
                $id = CM_FIDO_Door_Settings::gameNames()[strtoupper($argument)] ?? null;
                if ($id === null || !isset($this->availableDoors()[$id])) {
                    $this->printLine('Game unavailable. Enter GAME to list available games.');
                    $this->prompt();
                    return;
                }
                $this->doorsMenu = true;
                $this->menu = $this->displayLines = $this->doorsShown = [];
                $this->launchDoor($id);
                return;
            }
            if (class_exists('CM_FIDO_Fleet_Commands')) {
                // An optional game name leaves legacy GAME NEW, GAME FIRE, etc. intact.
                $this->fleetCommand(preg_replace('/^FLEET(?: +|$)/iD', '', $argument));
                return;
            }
        }
        if ($this->doorsMenu) {
            $this->dispatchDoors($command, $argument);
            return;
        }
        if (!$this->mail && !$this->fido && $command === 'DOORS' && $this->canUseDoors()) {
            $this->doorsMenu = true;
            $this->showDoors(true);
            return;
        }
        $wasMailContext = $this->mail || $this->fido;
        $previousMenu = $this->automaticMenuEnabled() ? $this->menuLocation() : '';
        if ($this->displayTransport !== '') {
            if ($this->reader !== null && $this->menuEnabled() && $command === 'L' && $argument === '') {
                $this->readerKey('REFRESH');
                return;
            }
            $this->reader = null;
            $this->menu = $this->displayLines = [];
            $this->areaMenuTitle = '';
            $this->areaCounts = false;
            if ((($command === 'HELP' && $argument !== '' && strcasecmp($argument, 'MENU') !== 0)
                || ($command === 'MAIL' && strcasecmp($argument, 'HELP') === 0))
                && $this->interactiveGuide() && class_exists('CM_FIDO_Help_Registry')) {
                $topic = $command === 'MAIL' ? 'mailbox commands' : $argument;
                $this->printMailResult('MAIL', CM_FIDO_Help_Registry::terminal($topic, $this->treeCaller()['sysop'], $this->userId, $this->packetId));
                $this->prompt();
                return;
            }
            if ($command === 'SYSOP' && in_array(strtoupper($argument), ['MENU', 'HELP'], true)) {
                $this->sysopMenu(strcasecmp($argument, 'MENU') === 0);
                $this->prompt();
                return;
            }
            if ($command === 'MENU' && strcasecmp($argument, 'OFF') === 0) {
                $this->chooseMenus(false);
                $this->printLine('Menu mode off. Enter MENU to turn it back on.');
                $this->prompt();
                return;
            }
            if ($command === 'MENU' && $this->ansiDisplay()) {
                $this->chooseMenus(true);
                $this->openMenu(true);
                $this->prompt();
                return;
            }
        }
        if (!$this->mail && !$this->fido) {
            $aliases = [
                'B' => 'BYE', 'C' => 'CONNECT', 'CON' => 'CONNECT', 'H' => 'HELP', 'I' => 'INFO',
                'L' => 'LINKS', 'M' => 'MHEARD', 'MH' => 'MHEARD', 'N' => 'NODES', 'P' => 'PORTS',
                'Q' => 'QUIT', 'R' => 'ROUTES', 'S' => 'STATS', 'U' => 'USERS', 'V' => 'VERSION',
            ];
            $command = $aliases[$command] ?? $command;
        }
        if ($command === 'BYE' || $command === 'QUIT' || ($this->mail && $command === 'B')) {
            $this->printLine('73');
            $this->closing = true;
            return;
        }
        if ($command === 'SYSOP' && strcasecmp($argument, 'WORKERS') === 0) {
            $this->printMailResult('WORKERS', CM_FIDO_Packet_Terminal_Data::workerStatus($this->userId));
            $this->prompt();
            return;
        }
        if ($command === 'SETTINGS') {
            $this->callerSettings($argument);
            $this->prompt();
            return;
        }
        if ($command === 'MAIL' && class_exists('CM_FIDO_Mailbox_UI')) {
            $output = CM_FIDO_Mailbox_UI::terminal($this->userId,$this->packetId,$argument,$this->packet,
                (int)($this->station['mail_access_port'] ?? 0),true);
            $this->printMailResult('MAIL', $output);
            $this->prompt();
            return;
        }
        if ($command === 'NEWMAIL') {
            if (!$this->newMail($argument)) {
                $this->prompt();
            }
            return;
        }
        if ($command === 'BBSLIST' && !$this->fido && $this->interactiveGuide()) {
            $this->searchBbsDirectory($argument);
            $this->prompt();
            return;
        }
        if (($this->mail || $this->fido) && $command === 'QWK') {
            $this->offlineMail($argument);
            if ($this->download === null) {
                $this->prompt();
            }
            return;
        }
        if (($this->mail || $this->fido) && $this->openReader($command, $argument)) {
            return;
        }
        if ($this->fido) {
            $this->dispatchFido($command, $argument);
        } elseif ($this->mail) {
            $this->dispatchMail($command, $argument);
        } else {
            $this->dispatchNode($command, $argument);
        }
        if ($this->winlinkGateway === null && !is_resource($this->remote) && $this->draft === null && $this->loginStage === '') {
            if ($this->js8Console === null && $previousMenu !== '' && $this->chatSession === '' && $this->automaticMenuEnabled()
                && $this->menu === [] && $this->displayLines === [] && $previousMenu !== $this->menuLocation()) {
                $this->openMenu(true);
            }
            if ($wasMailContext && !$this->mail && !$this->fido && !$this->expert && $this->menuMode && !$this->ansiDisplay()) {
                $this->showCustomMenu(false);
            }
            $this->prompt();
        }
    }

    private function callerPreferences(): array
    {
        return class_exists('CM_FIDO_Caller_Settings')
            ? CM_FIDO_Caller_Settings::preferences($this->userId, $this->packetId) : [];
    }

    private function callerSettings(string $argument): void
    {
        $account = class_exists('CM_FIDO_Caller_Settings') ? CM_FIDO_Caller_Settings::account($this->userId, $this->packetId) : null;
        if (!$account) {
            $this->printLine('Sign in to view caller settings.');
            return;
        }
        [$field, $value] = array_pad(preg_split('/\s+/', trim($argument), 2), 2, '');
        $field = strtolower($field);
        $forceText = $field === 'help' && $value === '';
        if ($forceText) { $field = ''; }
        if ($field==='notify') {
            try {
                $this->printLine(CM_FIDO_Caller_Notices::terminal($this->userId,$this->packetId,$value));
            } catch (RuntimeException $error) {
                $this->printLine($error->getMessage());
            }
            return;
        }
        if ($field === 'profile') {
            [$key, $text] = array_pad(preg_split('/\s+/', $value, 2), 2, '');
            $this->printLine(CM_FIDO_Caller_Settings::terminal_profile($this->userId, $this->packetId, strtoupper($key), $text));
            return;
        }
        if ($field !== '') {
            $value = strtolower($value);
            if (!CM_FIDO_Caller_Settings::save($this->userId, $this->packetId, [$field => $value])) {
                $this->printLine('Invalid setting. Enter SETTINGS for the available choices.');
                return;
            }
            $this->loadDisplayPreference();
            if ($field === 'theme') { $this->applyCallerTheme(); }
            $this->printLine('Caller settings saved.');
            if (!$this->expert && in_array($field, ['display', 'menus', 'help', 'theme'], true)) {
                if ($this->menuEnabled()) {
                    $this->openMenu(true);
                } elseif ($field === 'display' && !$this->ansiDisplay() && $this->menuMode) {
                    $this->showNativeMenu();
                }
            }
            return;
        }
        if (!$forceText && $this->menuEnabled() && ($this->hasCustomScreen('settings') || $this->graphicalScreen('settings'))) {
            $choices = [];
            $saved = $this->callerPreferences();
            foreach (CM_FIDO_Terminal_Screens::entries('settings') as $cmd => $label) {
                [, $field, $value] = array_pad(explode(' ', strtolower($cmd), 3), 3, '');
                $choices[] = [$label . (($saved[$field] ?? '') === $value ? ' [Selected]' : ''), $cmd];
            }
            $choices = $this->decorateScreen('settings', $choices);
            $this->openAreaMenu('Caller Settings', $choices, false, false, false, 'settings');
            return;
        }
        foreach ($account as $label => $status) {
            $this->printLine($label . ': ' . $status);
        }
        $saved = $this->callerPreferences();
        foreach ([
            'newmail' => ['subscribed', 'all'], 'reader' => ['all', 'unread'],
            'display' => ['auto', 'ascii', 'cp437', 'utf8'], 'theme' => ['default', 'classic', 'amber', 'green'],
            'menus' => ['menu', 'text'],
            'help' => ['normal', 'expert'], 'protocol' => ['zmodem', 'ymodem'], 'quote' => ['on', 'off'],
        ] as $key => $choices) {
            $this->printLine('SETTINGS ' . strtoupper($key) . ' ' . implode('|', $choices)
                . ' [' . ($saved[$key] ?? $choices[0]) . ']');
        }
        $this->printLine('Expert help suppresses automatic menus; use MENU to display a menu or ? for command help.');
        $this->printLine('SETTINGS PROFILE NAME|QTH|ZIP|HOMEBBS [value]');
        $this->printLine('SETTINGS NOTIFY lists personal mail notification preferences.');
        $this->printLine('Use SP SYSOP from the BBS to contact the sysop.');
    }

    /** Return true when an ANSI reader or menu already drew the screen. */
    private function newMail(string $argument): bool
    {
        if (!class_exists('CM_FIDO_New_Mail') || !CM_FIDO_QWK_State::caller($this->userId, $this->packetId)) {
            $this->printLine('Sign in to your BBS account to scan new mail.');
            return false;
        }
        $argument = strtoupper($argument);
        if (preg_match('/^CATCHUP(?: (ALL))?(?: (CONFIRM))?$/D', $argument, $confirm)) {
            $all = ($confirm[1] ?? '') === 'ALL';
            $scope = $all ? 'all readable areas' : 'subscribed areas';
            if (($confirm[2] ?? '') !== 'CONFIRM') {
                $this->printLine('Mark remaining unread public messages in ' . $scope . ' as read? Enter NEWMAIL CATCHUP'
                    . ($all ? ' ALL' : '') . ' CONFIRM to continue.');
            } else {
                $this->printLine(CM_FIDO_New_Mail::catch_up($this->userId, $this->packetId, $all)
                    ? 'Marked the remaining messages in ' . $scope . ' as read.'
                    : 'Could not mark the messages as read.');
            }
            return false;
        }
        if (preg_match('/^OPEN ([1-9][0-9]{0,4})$/D', $argument, $match)) {
            $areas = CM_FIDO_New_Mail::scan($this->userId, $this->packetId, true);
            $area = $areas[(int) $match[1]] ?? null;
            $echo = $area && $area->network === 'echo';
            $owner = $echo ? $this->fidoOwner() : null;
            $echoArea = $owner ? CM_FIDO_EchoMail::terminal_area($area->area_tag, $owner) : null;
            if (!$area || ($echo && !$echoArea)) {
                $this->printLine('That conference has no unread messages or is unavailable.');
                return false;
            }
            $this->fido = $area->network === 'echo';
            $this->mail = !$this->fido;
            if ($this->fido) {
                $this->fidoArea = $area->area_tag;
                $this->netmailAuditMailbox = null;
            } else {
                $this->bulletinArea = $area->area_tag;
            }
            if ($this->openReader('L', '', true)) {
                return true;
            }
            if ($this->fido) {
                $rows = CM_FIDO_EchoMail::terminal_reader_rows($owner, $echoArea, PHP_INT_MAX, true);
            } else {
                $reader = CM_FIDO_Packet_Bulletins::reader_id($this->userId, $this->packetId);
                $rows = CM_FIDO_Packet_Bulletins::terminal_reader_rows($reader, $area->area_tag, PHP_INT_MAX, true);
            }
            foreach (array_slice($rows, 0, 20) as $row) {
                $date = $this->fido ? CM_FIDO_Packed_Message::origin_time($row->ftn_date) . ' ' : '';
                $this->printLine(sprintf('%d %s%-10s %s', $row->id, $date, $row->from_field, $row->subject));
            }
            $this->printLine('R number reads a message. NEWMAIL returns to the scan.');
            return false;
        }
        if (!preg_match('/^(?:(ALL|SUBSCRIBED)(?: |$))?([0-9]{1,5})?$/D', $argument, $match)) {
            $this->printLine('Use NEWMAIL [ALL] [after-number], NEWMAIL OPEN number, or NEWMAIL CATCHUP [ALL].');
            return false;
        }
        $scope = $match[1] ?? '';
        $all = $scope === 'ALL' || ($scope === '' && ($this->callerPreferences()['newmail'] ?? '') === 'all');
        $after = (int) ($match[2] ?? 0);
        $areas = CM_FIDO_New_Mail::scan($this->userId, $this->packetId, $all);
        if ($areas === null) {
            $this->printLine('The New Mail scan is unavailable.');
            return false;
        }
        $areas = array_filter($areas, static fn(int $number): bool => $number > $after, ARRAY_FILTER_USE_KEY);
        $title = $all ? 'New Mail > All readable areas' : 'New Mail > Subscribed areas';
        $page = array_slice($areas, 0, 15, true);
        $command = 'NEWMAIL' . ($all ? ' ALL' : ' SUBSCRIBED');
        $next = count($areas) > count($page) ? $command . ' ' . array_key_last($page) : '';
        if ($this->menuEnabled()) {
            $choices = [];
            foreach ($page as $number => $area) {
                $choices[] = [$area->area_tag . ($area->network === 'echo' ? ' [Echo]' : ' [Packet]') . ' (' . $area->unread . ' unread)', 'NEWMAIL OPEN ' . $number];
            }
            if ($next !== '') {
                $choices[] = ['More areas', $next];
            }
            $choices[] = [$all ? 'Subscribed areas' : 'All readable areas', $all ? 'NEWMAIL SUBSCRIBED' : 'NEWMAIL ALL'];
            if ($areas) {
                $choices[] = ['Catch up / Mark all read', 'NEWMAIL CATCHUP' . ($all ? ' ALL' : '')];
            }
            $this->openAreaMenu($title, $choices, false, false, false, 'newmail');
            if (!$page) {
                $this->printLine('No unread messages in this view.');
            }
            return true;
        }
        $this->printLine($title);
        foreach ($page as $number => $area) {
            $this->printLine(sprintf('%5d  %s  %-24s %d unread', $number,
                $area->network === 'echo' ? 'Echo  ' : 'Packet', $area->area_tag, $area->unread));
        }
        if (!$page) {
            $this->printLine('No unread messages in this view.');
        }
        if ($next !== '') {
            $this->printLine('More: ' . $next);
        }
        $this->printLine('NEWMAIL OPEN number  |  NEWMAIL ALL  |  NEWMAIL CATCHUP [ALL]');
        return false;
    }

    private function offlineMail(string $argument): void
    {
        if (!class_exists('CM_FIDO_QWK_State') || !CM_FIDO_QWK_State::caller($this->userId, $this->packetId)) {
            $this->printLine('Sign in to your BBS account to use offline mail.');
            return;
        }
        if ($this->packet || $this->bpqTerm) {
            $this->printLine('Use Telnet, SSH, or the BBS web page to manage offline mail.');
            return;
        }
        [$command, $value] = array_pad(preg_split('/\s+/', $argument, 2), 2, '');
        if ($command === '' && $this->menuEnabled() && ($this->hasCustomScreen('offline') || $this->graphicalScreen('offline'))) {
            $choices = [];
            foreach (CM_FIDO_Terminal_Screens::entries('offline') as $cmd => $label) {
                $choices[] = [$label, $cmd];
            }
            $choices = $this->decorateScreen('offline', $choices);
            $this->openAreaMenu('Offline Mail', $choices, false, false, false, 'offline');
            return;
        }
        switch (strtoupper($command)) {
            case 'DOWNLOAD':
                $this->downloadQwk(strtolower($value !== '' ? $value : ($this->callerPreferences()['protocol'] ?? 'zmodem')));
                return;
            case 'PRIVATE':
                if ($value === '') {
                    $caller = CM_FIDO_QWK_State::caller($this->userId, $this->packetId);
                    $this->printLine('QWK PRIVATE ' . (($caller && CM_FIDO_QWK_State::private_enabled($caller)) ? 'ON' : 'OFF') . ' (conference 0).');
                } elseif (in_array(strtoupper($value), ['ON', 'OFF'], true)) {
                    $saved = CM_FIDO_QWK_State::set_private($this->userId, $this->packetId, strtoupper($value) === 'ON');
                    $this->printLine($saved ? 'Private offline mail preference saved.' : 'Private offline mail is unavailable for this account.');
                } else {
                    $this->printLine('Use QWK PRIVATE ON or OFF.');
                }
                return;
            case 'UPLOAD':
                $this->uploadRep(strtolower($value ?: 'ymodem'));
                return;
            case 'WEB':
                $code = CM_FIDO_QWK_State::issue_ticket($this->userId, $this->packetId);
                if ($code === null) {
                    $this->printLine('Could not open offline file transfer.');
                    return;
                }
                $this->printLine('Open ' . CM_FIDO_QWK_Web::url());
                $this->printLine('Terminal transfer code (one use, five minutes): ' . $code);
                return;
            case 'ALL':
            case 'SELECT':
                $all = strtoupper($command) === 'ALL';
                $numbers = $all ? [] : preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($numbers as $number) {
                    if (!preg_match('/^[0-9]{1,5}$/D', $number)) {
                        $this->printLine('Use QWK SELECT followed by conference numbers.');
                        return;
                    }
                }
                $saved = CM_FIDO_QWK_State::save_scan($this->userId, $this->packetId, $all ? 'all' : 'selected', array_map('intval', $numbers));
                $this->printLine($saved ? 'Offline scan saved.' : 'Could not save the scan. Check the conference numbers.');
                return;
            case 'AREAS':
                if ($value !== '' && !ctype_digit($value)) {
                    $this->printLine('Use QWK AREAS [after-number].');
                    return;
                }
                $scan = CM_FIDO_QWK_State::scan($this->userId, $this->packetId);
                if ($scan === null) {
                    $this->printLine('The conference list is unavailable.');
                    return;
                }
                $after = (int) $value;
                $shown = 0;
                foreach ($scan['available'] as $number => $area) {
                    if ($number <= $after || empty($area->downloadable)) {
                        continue;
                    }
                    if ($shown === 15) {
                        $this->printLine('More: QWK AREAS ' . $after);
                        return;
                    }
                    $this->printLine(sprintf('%5d %s %s %s', $number, isset($scan['conferences'][$number]) ? '*' : ' ',
                        $area->network === 'packet' ? 'Packet' : 'Echo', $area->area_tag));
                    $after = $number;
                    $shown++;
                }
                if ($shown === 0) {
                    $this->printLine('No more offline conferences.');
                }
                return;
            default:
                $this->printLine('QWK DOWNLOAD [ZMODEM|YMODEM], QWK UPLOAD [YMODEM|ZMODEM], QWK PRIVATE [ON|OFF], QWK WEB, QWK AREAS [after-number], QWK ALL, QWK SELECT [numbers]. * marks scanned areas.');
                $this->printLine('Private REP: reply to owned Personal Mail or confirmed FTN NetMail, or create conference 0 mail with no reference; use CALL, CALL@route, CALL@JS8, SMTP (TO: email), FTN (ADDRESS: and TO: body lines).');
        }
    }

    private function fileCaller(): ?array
    {
        return !$this->bpqTerm && (!$this->packet || $this->yappPolicy() !== [])
            && class_exists('CM_FIDO_Files') && CM_FIDO_Files::terminal_enabled()
            ? CM_FIDO_QWK_State::caller($this->userId, $this->packetId) : null;
    }

    private function yappPolicy(bool $refresh = false): array
    {
        $port = (int) ($this->station['ax25_file_port'] ?? 0);
        if (!$this->packet || $port < 1 || !class_exists('CM_FIDO_Radio_Link_Options')) {
            return [];
        }
        $policy = CM_FIDO_Radio_Link_Options::configured($port, $refresh);
        return !empty($policy['yapp']) && !empty($policy['rate']) ? $policy : [];
    }

    private function fileDirectoryMenu(string $title, array $choices, string $back): void
    {
        $this->areaScreen = 'file_areas';
        $this->areaMenuTitle = $title;
        $this->areaCounts = false;
        $this->menu = array_merge([[$back, 'BACK']], $choices);
        $this->menuIndex = $choices ? 1 : 0;
        $this->drawMenu(true);
    }

    private function showFileDirectory(array $caller): void
    {
        $this->fileListOpen = $this->fileNew = $this->moreFiles = false;
        $this->fileArea = 0;
        $this->filePage = 1;
        $this->fileSearch = $this->fileSince = '';
        $folders = [];
        foreach (CM_FIDO_Files::directory_entries($caller) as $id => $area) {
            $count = $area['published_count'];
            $status = $area['can_list'] ? $count . ($count === 1 ? ' file' : ' files') : 'Upload only';
            $description = trim(preg_replace('/\s+/', ' ', $area['description']));
            $label = $id . '  [DIR] ' . $area['name'] . '  (' . $status . ')';
            $folders[] = [$label . ($description === '' ? '' : '  ' . $description), 'AREA ' . $id];
        }
        if ($this->menuEnabled()) {
            $this->fileDirectoryMenu('File Directory', $folders, 'Back to previous menu');
        } else {
            $this->printLine('File Directory');
            foreach ($folders as [$label]) { $this->printLine($label); }
            $this->printLine('Enter a folder number or AREA <id>. SEARCH <words> | NEW | HELP | BACK');
        }
        if (!$folders) { $this->printLine('No file areas available.'); }
    }

    private function showFileAreas(): void
    {
        $caller = $this->fileCaller();
        if ($this->interactiveGuide() && $caller) {
            $this->showFileDirectory($caller);
            return;
        }
        if ($this->menuEnabled() && ($this->hasCustomScreen('file_areas') || $this->graphicalScreen('file_areas'))) {
            $choices = [['All readable areas', 'AREA 0']];
            foreach (CM_FIDO_Files::areas() as $area) {
                if ($area['can_list'] || ($area['can_upload'] && !empty($caller['verified']))) {
                    $choices[] = [$area['name'] . (!$area['can_list'] ? ' (upload only)' : ''), 'AREA ' . (int) $area['id']];
                }
            }
            $this->openAreaMenu('File Areas', $choices, false, false, false, 'file_areas');
            return;
        }
        $this->printLine('File areas');
        $this->printLine('0  All readable areas');
        foreach (CM_FIDO_Files::areas() as $area) {
            if ($area['can_list'] || ($area['can_upload'] && !empty($caller['verified']))) {
                $this->printLine($area['id'] . '  ' . $area['name'] . (!$area['can_list'] ? ' (upload only)' : ''));
            }
        }
    }

    private function printScreenHelp(): void
    {
        if ($this->interactiveGuide()) {
            $this->printLine('MAIN or MENU ROOT - Main menu. BACK - Up one menu. BBS - Packet mail. GUIDE HELP - Quick guide. HELP menus - Menu guide. HELP TOPICS - Manual. HELP SEARCH words - Find a topic.');
        }
        if (!$this->fido && !$this->filesMenu && !$this->doorsMenu && $this->hasBbsDirectory()) {
            $this->printLine(CM_FIDO_Native_Help::BBS_DIRECTORY);
        }
        if ($this->treeRoot() !== '') {
            $this->printLine('MENU redraws. MENU ROOT returns to the first menu. BACK goes up. HELP MENU explains visible choices. MENU OFF restores direct commands.');
        }
        if ($this->displayTransport !== '') {
            $this->printLine('DISPLAY ANSI (CP437) / UTF8 - graphics; MENU - current menu; MENU OFF / DISPLAY TEXT (ASCII) - native text. Expert help suppresses automatic menus; MENU and ? remain available. On numbered menus, type the full number and press Enter.');
        }
    }

    private function printFileHelp(): void
    {
        $this->printScreenHelp();
        if ($this->interactiveGuide()) {
            $this->printLine('SORT NAME or SORT DATE toggles order. BACK or 0 returns one level.');
        }
        $this->printLine('AREAS, AREA <id>, LIST, SEARCH <words>, NEW [YYYY-MM-DD], MORE, PREV');
        $this->printLine('INFO <id>, BROWSE <id> [page], GET <id>' . ($this->packet ? ' [YAPP]' : ' [YMODEM|ZMODEM]'));
        $this->printLine('Browse ZIP, TAR, ARJ, and with the optional decoder 7z, RAR, LZH and extended/compressed TAR.');
        if (!$this->packet) {
            $this->printLine('MARK <ids>, UNMARK <ids>, BATCH [LIST|CLEAR|YMODEM|ZMODEM]');
            $this->printLine('UPLOAD [YMODEM|ZMODEM] <area-id> <description>, BACK');
        } else {
            $this->printLine('Start YAPP receive in your packet terminal. BACK returns to the node.');
        }
        $this->printLine('Transit-only file echoes are private; sysops manage FileFix and downlinks in File Settings.');
    }

    private function showFolderFiles(array $rows, string $title): void
    {
        $order = match ($this->fileSort) {
            'name_asc' => 'Name A-Z', 'name_desc' => 'Name Z-A',
            'date_asc' => 'Date oldest first', default => 'Date newest first',
        };
        $heading = $title . ' | Page ' . $this->filePage;
        $choices = [
            ['Sort by Name' . (str_starts_with($order, 'Name') ? '  [' . $order . ']' : ''), 'SORT NAME'],
            ['Sort by Date' . (str_starts_with($order, 'Date') ? '  [' . $order . ']' : ''), 'SORT DATE'],
        ];
        if (!$this->menuEnabled()) {
            $this->printLine($heading . ' | ' . $order);
            $this->printLine('SORT NAME | SORT DATE | INFO <id> | GET <id> | BACK');
        }
        foreach (array_slice($rows, 0, 10) as $file) {
            $id = (int) $file['id'];
            $label = (in_array($id, $this->fileBatch, true) ? '*' : '') . '#' . $id . '  ' . $file['filename']
                . '  ' . get_date_from_gmt($file['reviewed_at'], 'Y-m-d') . '  ' . size_format((int) $file['byte_count'])
                . ($this->fileArea ? '' : '  ' . $file['area_name']);
            $choices[] = [$label, 'INFO ' . $id];
            if (!$this->menuEnabled()) { $this->printLine($label); }
        }
        if ($this->filePage > 1) { $choices[] = ['Previous page (PREV)', 'PREV']; }
        if ($this->moreFiles) { $choices[] = ['Next page (MORE)', 'MORE']; }
        if ($this->menuEnabled()) {
            $this->fileDirectoryMenu($heading, $choices, 'Back to File Directory');
        } else {
            if ($this->moreFiles) { $this->printLine('MORE for next page.'); }
            if ($this->filePage > 1) { $this->printLine('PREV for previous page.'); }
        }
        if (!$rows) {
            $this->printLine($this->fileArea && !$this->fileNew && $this->fileSince === '' && $this->fileSearch === ''
                ? 'This folder is empty.' : 'No matching files.');
        }
    }

    private function showFiles(): void
    {
        $title = 'All readable areas';
        if ($this->interactiveGuide()) {
            $this->fileListOpen = true;
            $this->moreFiles = false;
            if ($this->fileArea) {
                $folder = CM_FIDO_Files::caller_area($this->fileArea, $this->fileCaller() ?? []);
                if (!$folder) { $this->printLine('Area unavailable.'); return; }
                $title = $folder['name'];
                if (!$folder['can_list']) {
                    $this->printLine($title . ' (Upload only)');
                    $this->printLine($this->canDownload() ? 'UPLOAD ' . $this->fileArea . ' <description> | BACK'
                        : 'Upload through the web File Directory or binary Telnet. BACK to return.');
                    return;
                }
            }
        }
        if ($this->fileNew && !$this->fileVisit) {
            $this->printLine('Previous visit scan unavailable.');
            return;
        }
        $rows = CM_FIDO_Files::catalog_rows($this->fileArea, $this->fileSearch, $this->fileSince, $this->filePage, 10, $this->fileNew ? $this->fileVisit : null, $this->fileSort);
        $this->moreFiles = count($rows) > 10;
        if ($this->interactiveGuide()) {
            $this->showFolderFiles($rows, $title);
            return;
        }
        foreach (array_slice($rows, 0, 10) as $file) {
            $date = get_date_from_gmt($file['reviewed_at'], 'Y-m-d');
            $this->printLine((in_array((int) $file['id'], $this->fileBatch, true) ? '*' : '') . '#' . $file['id'] . '  ' . $file['filename'] . '  (' . size_format((int) $file['byte_count'])
                . ', ' . $date . ', ' . $file['area_name'] . ')');
        }
        if (!$rows) {
            $this->printLine('No matching files.');
        }
        if ($this->moreFiles) {
            $this->printLine('Enter MORE for the next page.');
        }
    }

    private function leaveFiles(): void
    {
        $this->filesMenu = false;
        $this->fileBatch = [];
        $this->fileVisit = null;
        $this->fileNew = false;
        $this->menu = [];
        if ($this->automaticMenuEnabled()) {
            $this->openMenu(true);
        } elseif (!$this->expert && $this->menuMode) { $this->showCustomMenu(false); }
        $this->prompt();
    }

    private function dispatchFiles(string $command, string $argument): void
    {
        $caller = $this->fileCaller();
        if (!$caller) {
            $this->printLine('File areas are unavailable.');
            $this->leaveFiles();
            return;
        }
        if ($this->interactiveGuide()) {
            if ($argument === '' && ctype_digit($command)) {
                if ($command === '0') {
                    $command = 'BACK';
                } else {
                    $argument = $command;
                    $command = $this->fileListOpen ? 'INFO' : 'AREA';
                }
            }
            if ($command === 'BACK' && $this->fileListOpen) {
                $command = 'AREAS';
            }
            if ($command === 'SORT') {
                $key = strtolower($argument);
                if (!$this->fileListOpen || !in_array($key, ['name', 'date'], true)) {
                    $this->printLine('Open a folder, then use SORT NAME or SORT DATE.');
                } else {
                    $default = $key === 'name' ? 'name_asc' : 'date_desc';
                    $this->fileSort = $this->fileSort === $default ? ($key === 'name' ? 'name_desc' : 'date_asc') : $default;
                    $this->filePage = 1;
                    $this->showFiles();
                }
                $this->prompt();
                return;
            }
        }
        switch ($command) {
            case 'BYE':
            case 'QUIT':
                $this->printLine('73');
                $this->closing = true;
                return;
            case 'BACK':
            case 'NODE':
                $this->leaveFiles();
                return;
            case 'MENU':
                if (strcasecmp($argument, 'OFF') === 0) {
                    $this->chooseMenus(false);
                } elseif ($this->ansiDisplay()) {
                    $this->chooseMenus(true);
                }
                $this->showFilesScreen();
                break;
            case 'AREAS':
                $this->showFileAreas();
                break;
            case 'AREA':
                $id = ctype_digit($argument) ? (int) $argument : -1;
                $available = $id === 0;
                foreach (CM_FIDO_Files::areas() as $area) {
                    $available = $available || ((int) $area['id'] === $id && ($area['can_list'] || ($area['can_upload'] && $caller['verified'])));
                }
                if (!$available) {
                    $this->printLine('Choose an area from AREAS.');
                    break;
                }
                $this->fileArea = $id;
                $this->fileSort = 'date_desc';
                $this->fileSearch = $this->fileSince = '';
                $this->fileNew = false;
                $this->filePage = 1;
                $this->showFiles();
                break;
            case 'LIST':
            case 'SEARCH':
            case 'NEW':
                if ($command === 'NEW' && $argument !== '' && !CM_FIDO_Files::valid_date($argument)) {
                    $this->printLine('Use NEW or NEW YYYY-MM-DD.');
                    break;
                }
                $this->fileSearch = $command === 'SEARCH' ? $argument : '';
                $this->fileSince = $command === 'NEW' ? $argument : '';
                $this->fileNew = $command === 'NEW' && $argument === '';
                $this->filePage = 1;
                $this->showFiles();
                break;
            case 'MORE':
            case 'PREV':
                if ($command === 'MORE' && $this->moreFiles) {
                    ++$this->filePage;
                    $this->showFiles();
                } elseif ($command === 'PREV' && $this->filePage > 1) {
                    --$this->filePage;
                    $this->showFiles();
                } else {
                    $this->printLine('No more files in that direction.');
                }
                break;
            case 'INFO':
                $file = ctype_digit($argument) ? CM_FIDO_Files::file_details((int) $argument) : null;
                if (!$file) {
                    $this->printLine('File unavailable. Use INFO <id>.');
                    break;
                }
                $this->printLine('#' . $file['id'] . '  ' . $file['filename'] . '  (' . $file['byte_count'] . ' bytes)');
                $this->printLine($file['area_name'] . '  ' . get_date_from_gmt($file['reviewed_at'], 'Y-m-d'));
                $this->printLine($file['description']);
                $this->printLine($file['can_download'] ? 'Use GET ' . $file['id'] . ' to download.' : 'Downloads are disabled in this area.');
                if ($this->interactiveGuide()) { $this->printLine('MENU returns to the list. BACK opens the directory.'); }
                break;
            case 'BROWSE':
                if (!preg_match('/^([1-9][0-9]{0,18})(?: +([1-9][0-9]{0,5}))?$/D', $argument, $parts)) {
                    $this->printLine('Use BROWSE <id> [page].');
                    break;
                }
                $page = (int) ($parts[2] ?? 1);
                $archive = CM_FIDO_Files::archive_rows((int) $parts[1], $page, 15);
                if (!$archive) {
                    $this->printLine('Archive listing unavailable or unsupported.');
                    break;
                }
                $this->printLine($archive['filename'] . ': ' . $archive['total'] . ' entries.');
                foreach ($archive['rows'] as $entry) {
                    $this->printLine(wp_check_invalid_utf8(substr($entry['name'], 0, 120), true) . '  ' . ($entry['directory'] ? '<DIR>' : size_format($entry['size'])));
                }
                if ($archive['more']) {
                    $this->printLine('More: BROWSE ' . $parts[1] . ' ' . ($page + 1));
                }
                break;
            case 'MARK':
            case 'UNMARK':
                $this->markFiles($argument, $command === 'MARK');
                break;
            case 'DOWNLOADS':
                $rows = CM_FIDO_Files::recentDownloads($caller['key']);
                if (!$rows) $this->printLine('No recent downloads available.');
                foreach ($rows as $row) {
                    $this->printLine('#'.$row['id'].' '.$this->screenText($row['filename']).' '.$row['received_at'].' UTC');
                }
                break;
            case 'BATCH':
                $this->batchFiles($argument, $caller['key']);
                if ($this->download !== null) {
                    return;
                }
                break;
            case 'UPLOAD':
                $this->uploadCatalogFile($argument);
                if ($this->download !== null) {
                    return;
                }
                break;
            case 'GET':
                $this->downloadCatalogFile($argument, $caller['key']);
                if ($this->download !== null) {
                    return;
                }
                break;
            default:
                $this->printFileHelp();
        }
        $this->prompt();
    }

    private function markFiles(string $argument, bool $mark): void
    {
        $ids = preg_split('/[\s,]+/', trim($argument), -1, PREG_SPLIT_NO_EMPTY);
        if (!$ids || count($ids) > 20) {
            $this->printLine('Use ' . ($mark ? 'MARK' : 'UNMARK') . ' <ids>; maximum 20.');
            return;
        }
        $selected = $this->fileBatch;
        foreach ($ids as $id) {
            if (!preg_match('/^[1-9][0-9]{0,18}$/D', $id)) {
                $this->printLine('Invalid file ID; selection unchanged.');
                return;
            }
            $number = (int) $id;
            if ($mark) {
                $details = CM_FIDO_Files::file_details($number);
                if (!$details || !$details['can_download']) {
                    $this->printLine('File #' . $number . ' is unavailable; selection unchanged.');
                    return;
                }
                if (!in_array($number, $selected, true)) {
                    $selected[] = $number;
                }
            } else {
                $selected = array_values(array_diff($selected, [$number]));
            }
        }
        if (count($selected) > 20) {
            $this->printLine('Maximum 20 selected files; selection unchanged.');
            return;
        }
        $this->fileBatch = $selected;
        $this->printLine(count($selected) . ' selected. BATCH LIST shows your selection.');
    }

    private function batchFiles(string $argument, string $callerKey): void
    {
        $command = strtoupper(trim($argument));
        if ($command === 'CLEAR') {
            $this->fileBatch = [];
            $this->printLine('Batch selection cleared.');
            return;
        }
        if ($command === 'LIST') {
            foreach ($this->fileBatch as $id) {
                $file = CM_FIDO_Files::file_details($id);
                $this->printLine('#' . $id . ' ' . ($file && $file['can_download'] ? $file['filename'] . ' (' . size_format((int) $file['byte_count']) . ')' : 'Unavailable'));
            }
            $this->printLine(count($this->fileBatch) . ' selected.');
            return;
        }
        $protocol = strtolower($command ?: ($this->callerPreferences()['protocol'] ?? 'zmodem'));
        if (!in_array($protocol, ['ymodem', 'zmodem'], true)) {
            $this->printLine('Use BATCH [LIST|CLEAR|YMODEM|ZMODEM].');
            return;
        }
        if (!$this->fileBatch || !$this->canDownload()) {
            $this->printLine('Select files with MARK and use binary Telnet in both directions.');
            return;
        }
        $names = [];
        foreach ($this->fileBatch as $id) {
            $file = CM_FIDO_Files::file_details($id);
            if (!$file || !$file['can_download']) {
                $this->printLine('File #' . $id . ' is unavailable. UNMARK it before starting.');
                return;
            }
            $name = strtolower(CM_FIDO_Files::terminal_filename($file['filename']));
            if (isset($names[$name]) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,95}$/iD', $name)) {
                $this->printLine('Batch contains duplicate or invalid transfer filenames. UNMARK an affected file.');
                return;
            }
            $names[$name] = true;
        }
        $queue = $this->fileBatch;
        $id = array_shift($queue);
        $first = CM_FIDO_Files::terminal_download($id);
        if (!$first) {
            $this->printLine('The first file cannot be opened.');
            return;
        }
        $this->batchFailure = '';
        $confirmed = function () use (&$id, $callerKey, $protocol): bool {
            if (!CM_FIDO_Files::record_terminal_download($id, $callerKey, $protocol)) {
                $this->batchFailure = 'Receiver confirmed file #' . $id . ' but the receipt could not be saved.';
                return false;
            }
            $this->fileBatch = array_values(array_diff($this->fileBatch, [$id]));
            return true;
        };
        $next = function () use (&$id, &$queue, $callerKey) {
            if (!$queue) {
                return null;
            }
            $id = array_shift($queue);
            $caller = $this->fileCaller();
            $details = $caller && $caller['key'] === $callerKey ? CM_FIDO_Files::file_details($id) : null;
            $file = $details && $details['can_download'] ? CM_FIDO_Files::terminal_download($id) : null;
            if (!$file) {
                $this->batchFailure = 'File #' . $id . ' became unavailable; remaining files stay selected.';
                return false;
            }
            return $file;
        };
        $this->printLine('Starting ' . count($this->fileBatch) . ' selected files in one ' . strtoupper($protocol) . ' session.');
        $this->beginDownload($protocol, $first['filename'], $first['stream'], $first['length'], null, $next, $confirmed);
    }

    private function uploadCatalogFile(string $argument): void
    {
        $protocol = 'ymodem';
        if (preg_match('/^(YMODEM|ZMODEM) +(.+)$/iD', $argument, $selection)) {
            $protocol = strtolower($selection[1]);
            $argument = $selection[2];
        }
        if (!preg_match('/^([1-9][0-9]{0,18}) +(.+)$/D', $argument, $parts)) {
            $this->printLine('Use UPLOAD [YMODEM|ZMODEM] <area-id> <description>.');
            return;
        }
        $area = (int) $parts[1];
        $description = sanitize_textarea_field($parts[2]);
        $limit = CM_FIDO_Files::terminal_upload_limit($this->userId, $this->packetId, $area);
        if (!$limit || $description === '' || strlen($description) > 4000 || !$this->canDownload()) {
            $this->printLine('Upload requires a verified caller, an upload-enabled area, description and binary Telnet. Private storage must be writable.');
            return;
        }
        $this->fileUpload = ['area' => $area, 'description' => $description];
        $this->suspendMonitorPane();
        $validator = static fn(string $name): bool => CM_FIDO_Files::valid_filename($name);
        $this->download = $protocol === 'zmodem' ? new CM_FIDO_Terminal_Zmodem_Upload(microtime(true), $limit, $validator)
            : new CM_FIDO_Terminal_Upload(microtime(true), $limit, $validator);
        $this->printLine('Start ' . strtoupper($protocol) . ' send of one file, maximum ' . size_format($limit) . '. Uploads await sysop review.');
        $this->pumpDownload();
    }

    private function downloadCatalogFile(string $argument, string $caller_key): void
    {
        if ($this->packet) {
            $this->downloadYapp($argument, $caller_key);
            return;
        }
        if (!preg_match('/^([1-9][0-9]*)(?: +(YMODEM|ZMODEM))?$/iD', $argument, $parts)) {
            $this->printLine('Use GET <id> [YMODEM|ZMODEM].');
            return;
        }
        if (!$this->canDownload()) {
            $this->printLine('Direct file transfer requires a Telnet client with binary mode enabled in both directions.');
            return;
        }
        $id = (int) $parts[1];
        $file = CM_FIDO_Files::terminal_download($id);
        if (!$file) {
            $this->printLine('File unavailable or download access is disabled.');
            return;
        }
        $protocol = strtolower($parts[2] ?? ($this->callerPreferences()['protocol'] ?? 'zmodem'));
        $this->beginDownload($protocol, $file['filename'], $file['stream'], $file['length'],
            static fn(): bool => CM_FIDO_Files::record_terminal_download($id, $caller_key, $protocol));
    }

    private function downloadYapp(string $argument, string $callerKey): void
    {
        if (!preg_match('/^([1-9][0-9]{0,18})(?: +YAPP)?$/iD', $argument, $parts)) {
            $this->printLine('Use GET <id> [YAPP].');
            return;
        }
        $policy = $this->yappPolicy(true);
        $id = (int) $parts[1];
        $details = CM_FIDO_Files::file_details($id);
        if (!$policy || !$details || !$details['can_download']) {
            $this->printLine('File unavailable or download access is disabled.');
            return;
        }
        $length = (int) $details['byte_count'];
        $paclen = max(1, (int) ($this->station['ax25_file_paclen'] ?? 180));
        $block = max(1, min(250, $paclen - 3));
        $budget = static fn(int $bytes): ?int => CM_FIDO_Radio_Link_Options::airtime(
            $bytes + 120 + 3 * (int) ceil($bytes / $block), (int) $policy['rate'], $paclen
        );
        $estimate = $budget($length);
        if ($length > (int) $policy['max_bytes'] || $estimate === null || $estimate > (int) $policy['max_seconds']) {
            $this->printLine('File exceeds this port\'s YAPP size or estimated airtime limit.');
            return;
        }
        $file = CM_FIDO_Files::terminal_download($id);
        if (!$file || $file['length'] !== $length) {
            if ($file) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Discard the worker's download descriptor if the source changed.
                fclose($file['stream']);
            }
            $this->printLine('File unavailable or changed. Try again.');
            return;
        }
        require_once __DIR__ . '/class-cm-fido-terminal-yapp.php';
        try {
            $this->download = new CM_FIDO_Terminal_Yapp($file['stream'], $file['filename'], $length, $block, hrtime(true) / 1e9);
        } catch (InvalidArgumentException $error) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Initialization failed before YAPP could take ownership of the descriptor.
            fclose($file['stream']);
            $this->printLine('Could not start YAPP.');
            return;
        }
        $this->downloadConfirmed = static fn(): bool => CM_FIDO_Files::record_terminal_download($id, $callerKey, 'yapp');
        $this->printLine(sprintf('%s (%d bytes, ~%d s airtime). Start YAPP receive.', $file['filename'], $length, $estimate));
    }

    private function downloadQwk(string $protocol): void
    {
        if (!in_array($protocol, ['ymodem', 'zmodem'], true)) {
            $this->printLine('Use QWK DOWNLOAD ZMODEM or QWK DOWNLOAD YMODEM.');
            return;
        }
        if (!$this->canDownload()) {
            $this->printLine('Direct file transfer requires a Telnet client with binary mode enabled in both directions.');
            return;
        }
        $userId = $this->userId;
        $packetId = $this->packetId;
        $packet = CM_FIDO_QWK_Mail::export($userId, $packetId);
        if (is_wp_error($packet)) {
            $this->printLine($packet->get_error_message());
            return;
        }
        $archive = $packet['archive'];
        $stream = fopen('php://temp', 'w+b'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use PHP stream operations for the binary terminal transfer.
        if ($stream === false) {
            $this->printLine('Could not open the retained offline packet.');
            return;
        }
        if (fwrite($stream, $archive) !== strlen($archive) || !rewind($stream)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Use PHP stream operations for the binary terminal transfer.
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use PHP stream operations for the binary terminal transfer.
            $this->printLine('Could not read the retained offline packet.');
            return;
        }
        $token = $packet['token'];
        $this->beginDownload($protocol, $packet['filename'], $stream, strlen($archive),
            static fn(): bool => CM_FIDO_QWK_State::acknowledge_packet($userId, $packetId, $token));
    }

    private function uploadRep(string $protocol): void
    {
        if (!in_array($protocol, ['ymodem', 'zmodem'], true)) {
            $this->printLine('Use QWK UPLOAD YMODEM, QWK UPLOAD ZMODEM or QWK WEB.');
            return;
        }
        $caller = CM_FIDO_QWK_State::caller($this->userId, $this->packetId);
        if (!$caller || !$caller['verified'] || !CM_FIDO_QWK_Codec::available()) {
            $this->printLine('REP upload requires a verified account and PHP ZIP.');
            return;
        }
        if (!$this->canDownload()) {
            $this->printLine('Direct REP upload requires binary Telnet in both directions. Use QWK WEB for other terminals.');
            return;
        }
        $this->suspendMonitorPane();
        $this->download = $protocol === 'zmodem' ? new CM_FIDO_Terminal_Zmodem_Upload(microtime(true), CM_FIDO_QWK_Codec::MAX_BYTES,
            static fn(string $name): bool => (bool) preg_match('/^[A-Za-z0-9_.-]{1,64}\.rep$/iD', $name)) : new CM_FIDO_Terminal_Upload(microtime(true));
        $this->printLine('Start ' . strtoupper($protocol) . ' send of one REP file (maximum 4 MiB).');
        $this->pumpDownload();
    }

    private function canDownload(): bool
    {
        return $this->telnet && $this->displayTransport === 'telnet' && $this->binaryInput && $this->binaryOutput
            && $this->download === null && !$this->closing && $this->loginStage === ''
            && $this->door === null && $this->winlinkGateway === null && $this->chatSession === '' && !is_resource($this->remote);
    }

    /**
     * Shared terminal entry for authorized files. Takes ownership of the stream.
     * The optional callback runs once after the receiver completes the protocol.
     *
     * @param resource $stream
     */
    private function beginDownload(string $protocol, string $filename, $stream, int $length, ?Closure $confirmed = null, ?Closure $nextFile = null, ?Closure $fileConfirmed = null): void
    {
        if (!$this->canDownload()) {
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use PHP stream operations for the binary terminal transfer.
            $this->printLine('This terminal session cannot start a file transfer.');
            return;
        }
        try {
            $this->download = new CM_FIDO_Terminal_Download($protocol, $filename, $stream, $length, microtime(true), $nextFile, $fileConfirmed);
        } catch (InvalidArgumentException $error) {
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use PHP stream operations for the binary terminal transfer.
            $this->printLine('Could not start the file transfer.');
            return;
        }
        $this->suspendMonitorPane();
        $this->downloadConfirmed = $confirmed;
        $this->printLine($filename . ' (' . $length . ' bytes). Start ' . strtoupper($protocol) . ' receive in your terminal.');
        $this->pumpDownload();
    }

    private function pumpDownload(): void
    {
        $transfer = $this->download;
        $bytes = $transfer->output();
        $this->output .= $transfer instanceof CM_FIDO_Terminal_Yapp ? $bytes : str_replace("\xff", "\xff\xff", $bytes);
        if ($transfer->result() === null) {
            return;
        }
        $confirmed = $this->downloadConfirmed;
        $fileUpload = $this->fileUpload;
        $this->fileUpload = null;
        $this->download = null;
        $this->downloadConfirmed = null;
        $this->afterCr = false;
        $this->resumeMonitorPane();
        if (($transfer instanceof CM_FIDO_Terminal_Upload || $transfer instanceof CM_FIDO_Terminal_Zmodem_Upload) && $transfer->result() && $fileUpload !== null) {
            $stream = $transfer->stream();
            $saved = $stream && CM_FIDO_Files::terminal_upload($this->userId, $this->packetId, $fileUpload['area'],
                $transfer->filename(), $fileUpload['description'], $stream);
            $transfer->close();
            $this->printLine($saved ? 'Upload received for sysop review.' : 'Upload completed but could not be recorded. Contact SYSOP.');
        } elseif (($transfer instanceof CM_FIDO_Terminal_Upload || $transfer instanceof CM_FIDO_Terminal_Zmodem_Upload) && $transfer->result()) {
            $results = CM_FIDO_QWK_Mail::import($this->userId, $this->packetId, $transfer->archive());
            $transfer->close();
            if (is_wp_error($results)) {
                $this->printLine('REP rejected: ' . $results->get_error_message());
            } else {
                foreach ($results as $result) {
                    $this->printLine('Conference ' . $result['conference'] . ': ' . $result['status'] . (empty($result['detail']) ? '' : ' - ' . $result['detail']));
                }
            }
        } elseif (!$transfer->result()) {
            $this->printLine('File transfer did not complete.');
            if ($this->batchFailure !== '') {
                $this->printLine($this->batchFailure);
            }
        } elseif ($confirmed !== null && !$confirmed()) {
            $this->printLine('File received, but the download receipt could not be saved.');
        } else {
            $this->printLine('File transfer complete.');
        }
        $this->batchFailure = '';
        $this->prompt();
    }

    public function sendingYapp(): bool
    {
        return $this->download instanceof CM_FIDO_Terminal_Yapp;
    }

    private function clearTerminalScreen(): void
    {
        $this->leaveScreenArtwork();
        $this->reader = null;
        $this->menu = $this->displayLines = [];
        $this->areaMenuTitle = '';
        $this->areaCounts = false;

        if (!$this->menuEnabled()) {
            // Local terminal emulators can clear the screen even with DISPLAY ASCII selected.
            if ($this->displayTransport !== '') {
                $this->clearCallerDisplay();
            } else {
                $this->output .= "\x0c";
            }
        }
        if ($this->filesMenu) {
            if ($this->menuEnabled()) {
                $this->clearCallerDisplay();
            }
            $this->showFilesScreen();
            $this->prompt();
            return;
        }
        if ($this->doorsMenu) {
            $this->showDoors(true);
            return;
        }
        if ($this->automaticMenuEnabled()) {
            $this->openMenu(true);
        }
        $this->prompt();
    }

    private function refreshCallerAccess(): bool
    {
        $identity = CM_FIDO_BPQ_Import::identity_by_id($this->packetId);
        if (!CM_FIDO_Terminal_Callers::active($identity)) {
            $this->leaveChat();
            $this->printLine('Terminal access is unavailable.');
            $this->closing = true;
            return false;
        }
        $this->pendingCaller = $identity->caller_state === 'pending';
        $this->userId = (int) $identity->wordpress_user_id;
        if ($this->userId > 0 && (!user_can($this->userId, 'read')
            || (!$identity->caller_login && class_exists(CM_FIDO_Accounts::class)
                && CM_FIDO_Accounts::webAccess($this->userId)==='blocked'))) {
            $this->printLine('Linked BBS account unavailable.');
            $this->closing = true;
            return false;
        }
        $sender = $this->userId > 0 ? CM_FIDO_Packet_Users::approved_sender_for_user($this->userId) : null;
        $this->callsign = (string) ($sender['callsign'] ?? $identity->callsign);
        return true;
    }

    private function dispatchNode(string $command, string $argument): void
    {
        if ($this->interactiveGuide() && class_exists(CM_FIDO_Accounts::class) &&
            ($command==='ACCOUNT' || (in_array($command,['PASSWD','PASSWORD'],true) && $argument===''
                && !$this->pendingCaller && CM_FIDO_Accounts::account($this->packetId,$this->userId)))) {
            $this->beginSecurity($command==='ACCOUNT'?strtolower(trim($argument)):'change');
            return;
        }
        if (in_array($command, ['PASSWD','PASSWORD'], true)) {
            if ($argument !== '' || !$this->terminalCaller || $this->packet
                || empty(CM_FIDO_BPQ_Import::identity_by_id($this->packetId)->caller_login)) {
                $this->printLine('Use PASSWD without arguments on a private terminal login with a terminal caller account.');
                return;
            }
            $this->loginStage = 'change-current';
            $this->printLine('Terminal password only. Use a secure connection. /ABORT cancels.');
            $this->output .= 'Current password: ';
            return;
        }
        if ($command==='APRS' && $this->interactiveGuide()) {
            global $wpdb;
            if (!CM_FIDO_APRS::enabled()) { $this->printLine('APRS is disabled.'); return; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest APRS receiver snapshot from the shared station table.
            $rows=$wpdb->get_results($wpdb->prepare('SELECT source_call,last_port,last_heard_at,latitude,longitude FROM %i WHERE is_active=1 ORDER BY last_heard_at DESC LIMIT 20',CM_FIDO_APRS::station_table()));
            $this->printLine('APRS received stations (UTC) - enter APRS to refresh');
            foreach ($rows as $r) $this->printLine("$r->last_heard_at  Port $r->last_port  $r->source_call  $r->latitude $r->longitude");
            return;
        }
        $listen=$command==='JS8' && $this->interactiveGuide() && preg_match('/^(?:HELP|CONSOLE|WHOHEARD|HEARD|ROUTE)(?: |$)/i',$argument);
        if ($this->pendingCaller && !$listen && !in_array($command, ['', '?', 'HELP', 'FIDO', 'BBS', 'INFO', 'PORTS', 'VERSION', 'STATUS'], true)) {
            $this->printLine('Approval pending. Use BBS to read or send to SYSOP, or FIDO to read netmail and echomail.');
            return;
        }
        if ($command === 'STATUS' && $this->terminalCaller) {
            $this->printLine($this->pendingCaller ? 'Terminal application pending.' : 'Terminal account approved.');
            if ($this->interactiveGuide()) $this->printLine('Listen with JS8 CONSOLE <port> or view received stations with APRS.');
            return;
        }
        switch ($command) {
            case '':
                return;
            case '?':
            case 'HELP':
                if ($this->terminalCaller && !$this->packet) $this->printLine('PASSWD - Change terminal password');
                $this->printScreenHelp();
                if (!$this->menuEnabled() && $this->hasCustomScreen('node')) {
                    $this->showNodeScreen();
                } else {
                    $this->printLine(CM_FIDO_Native_Help::NODE_HELP . ($this->fileCaller() ? ' FILES' : '')
                        . ($this->canUseDoors() ? ' DOORS GAME' : ($this->fleetPlayer() !== null ? ' GAME' : '')));
                }
                if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $this->printLine('SYSOP - Show node maintenance commands');
                }
                $this->printLine('MHEARD port [callsign pattern] shows elapsed time. MHU shows UTC; JS8 entries are observations.');
                $this->printLine('MON port [port ...] shows AX.25 headers, VARA events, and JS8 RX/TX activity. MON OFF stops monitoring.');
                if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $this->printLine('MON TRACE port peer [PAYLOAD] follows one local AX.25 link.');
                }
                $this->printLine('UNPROTO port [destination[,digipeaters]] sends UI frames on an enabled KISS port.');
                if (CM_FIDO_Packet_Chat::enabled()) {
                    $this->printLine('CHAT [topic] - Join packet chat');
                }
                return;
            case 'JS8':
                if ($argument === '' || strcasecmp($argument, 'HELP') === 0) {
                    $this->printLine('JS8 [port] callsign SNR?|INFO?|GRID?|STATUS?|HEARING?|WX?|QUERY CALL callsign?');
                    $this->printLine('JS8 WHOHEARD [band] | JS8 ROUTE callsign [band] - Read-only reception and path observations.');
                    $this->printLine('JS8 WHOHEARD 20M filters both HEARING and PSK Reporter; no band shows all.');
                    $this->printLine('JS8 HB [port] - Request a manual heartbeat (sysop).');
                    $this->printLine('JS8 Console sysops: TXQUEUE [ID] | TXQUEUE CANCEL ID | TXQUEUE HOLD/RESUME');
                    $this->printLine('RX STATUS | RX BUFFERS - Receive protection and incomplete assemblies.');
                    $this->printLine('Sysops: RIG STATUS in JS8 Console shows response ownership and AUTO.');
                    $this->printLine('JS8 HEARD callsign [band] - Show its latest HEARING report; partial is marked.');
                    $this->printLine('JS8 CONSOLE [port] - Open the JS8 activity and transmit console.');
                    $this->printLine('Console: SEND DESTCALL MSG TEXT (automatic) | RELAY RELAYCALL DESTCALL TEXT');
                    $this->printLine('OUTBOX | TRACK ID | CANCEL ID in Console. Relay permissions required.');
                    $this->printLine('TRACK shows TX times, duration and ACK evidence. TX completion is local.');
                    $this->printLine('Web: Received Map > Show Routes. Use JS8 Outbox in Personal Mail.');
                    $this->printLine('Cross-callsign TX: approved signed-in users on enabled ports unless blocked.');
                    $this->printLine('JS8Net: receive only. JS8Modem: eligible station and subscribed-group queries may reply. SPEED sets TX only. CLEAR or RESET clears your console.');
                    $this->printLine('In JS8 Console: DEBUG [ON|OFF] and SHOWHB [ON|OFF] save your display choices.');
                    $this->printLine('MON and CONSOLE show recent activity. Optional private RF archives are in WordPress Radio Activity Log.');
                    $this->printLine('Inside the console, use HELP for directed messages, MAILBOX and GET, WX?, and BULL commands.');
                    $this->printLine('JS8 GROUPMAIL [@GROUP ON|OFF] - Local Personal Mail subscriptions.');
                    $this->printLine('JS8 PICKUP [JS8|ALL|OFF] - Set or view your own RF pickup at the Node.');
                    $this->printLine('Read JS8 mail in Personal Mail. On RF, use MSG TO:, QUERY MSGS, and QUERY MSG <id>.');
                    return;
                }
                if (preg_match('/\AHB(?: +([0-9]{1,3}))?\z/iD', $argument, $heartbeat)) {
                    $this->printLine($this->requestJs8Heartbeat((int) ($heartbeat[1] ?? 0)));
                    return;
                }
                if ($this->js8ReachabilityCommand($argument, 0)) {
                    return;
                }
                if (preg_match('/\AHEARD(?: +(.*))?\z/iD', $argument, $heard)) {
                    foreach ($this->js8HeardLines($heard[1] ?? '') as $line) {
                        $this->printLine($line);
                    }
                    return;
                }
                if (preg_match('/\ACONSOLE(?: +(.*))?\z/iD', $argument, $console)) {
                    $this->openJs8Console($console[1] ?? '');
                    return;
                }
                if (preg_match('/\AGROUPMAIL(?: +(.+))?\z/iD', $argument, $groups)) {
                    $this->printLine(CM_FIDO_JS8_Group_Mail::preference($this->userId, $groups[1] ?? ''));
                    return;
                }
                if (preg_match('/\APICKUP(?: +(.+))?\z/iD', $argument, $pickup)) {
                    $this->printLine(CM_FIDO_JS8_Mail::terminalPreference($this->userId, $pickup[1] ?? ''));
                    return;
                }
                if (!preg_match('/\A(?:(\d{1,3}) +)?(\S+) +(.+)\z/D', $argument, $query)) {
                    $this->printLine('Use JS8 HELP for station query syntax.');
                    return;
                }
                $relayNumber = null;
                $error = CM_FIDO_JS8_Queries::request($this->userId, $this->packetId, (int) $query[1], $query[2], $query[3],
                    relayNumber: $relayNumber, terminal: true);
                if ($error === null && $relayNumber !== null) {
                    $this->printLine('JS8 request #' . $relayNumber . ' queued. Use TRACK in the Console.');
                    return;
                }
                $this->printLine($error ?? 'JS8 query queued. Watch MON for transmit and receive activity.');
                return;
            case 'FIDO':
                if ($this->userId === 0 && $this->packetId === 0) {
                    $this->fidoLogin = true;
                    $this->loginStage = 'username';
                    $this->output .= 'Login: ';
                } else {
                    $this->openFido();
                }
                return;
            case 'POLLNODES':
            case 'SENDNODES':
            case 'STARTPORT':
            case 'STOPPORT':
            case 'STARTROUTE':
            case 'STOPROUTE':
            case 'QUALITY':
            case 'FRACK':
            case 'RETRIES':
            case 'RESTART':
            case 'BEACON':
            case 'SYSOP':
                $help = CM_FIDO_Packet_Sysop::node($this->userId, $command, $argument, $this->station) ?? '';
                if ($command === 'SYSOP' && $argument === '' && CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $help .= "\nSYSOP WORKERS - Worker, timer, and host status";
                }
                $this->printLine($help);
                return;
            case 'NODES':
            case 'LINKS':
            case 'ROUTES':
            case 'STATS':
                $maintenance = CM_FIDO_Packet_Sysop::node($this->userId, $command, $argument, $this->station);
                if ($maintenance !== null) {
                    $this->printLine($maintenance);
                    return;
                }
                if (!$this->packetProfile()) {
                    $this->printLine('Sign in as an approved packet caller.');
                } else {
                    $this->printLine(CM_FIDO_Packet_Terminal_Data::topology($command, $argument, (string) ($this->station['status_path'] ?? '')));
                }
                return;
            case 'MHEARD':
            case 'MHU':
                $maintenance = CM_FIDO_Packet_Sysop::node($this->userId, $command, $argument, $this->station);
                if ($maintenance !== null) {
                    $this->printLine($maintenance);
                    return;
                }
                $this->printLine($this->packetProfile()
                    ? CM_FIDO_Packet_Terminal_Data::heard($command, $argument, [
                        1 => ['enabled' => !empty($this->station['mheard']), 'path' => (string) ($this->station['status_path'] ?? '')],
                        2 => ['enabled' => !empty($this->station['port2_mheard']), 'rows' => [CM_FIDO_Packet_Terminal_Activity::class, 'heardRows']],
                    ] + array_map(static fn(array $port): ?array => ($port['driver'] ?? 'kiss') === 'vara' ? null
                        : (in_array($port['driver'] ?? '', ['js8','js8net','js8modem'], true)
                            ? ['enabled'=>!empty($port['enabled']), 'js8_log'=>true]
                            : ['enabled'=>true, 'kiss_log'=>true]), CM_FIDO_KISS_Port_Settings::ports()))
                    : 'Sign in as an approved packet caller.');
                return;
            case 'USERS':
                if ($this->callsign === '') {
                    $this->printLine('Sign in as an approved packet user.');
                    return;
                }
                $this->refreshPresence();
                $users = CM_FIDO_Packet_Terminal_Activity::users();
                $this->printLine($users ? "Active terminal users:\n" . implode("\n", $users) : 'No active terminal users reported.');
                return;
            case 'CHAT':
                if (!CM_FIDO_Packet_Chat::enabled()) {
                    $this->printLine('CHAT is not available.');
                    return;
                }
                if (($this->userId === 0 && $this->packetId === 0) || ($this->terminalCaller && $this->callsign === '')) {
                    $this->printLine('Sign in with an approved callsign to use CHAT.');
                    return;
                }
                $this->joinChat($argument === '' ? 'general' : $argument);
                return;
            case 'UNPROTO':
                $this->openUnproto($argument);
                return;
            case 'CONNECT':
            case 'NC':
                if (strcasecmp($argument, 'CMS') === 0 && $this->telnet && $this->callsign !== '' && class_exists('CM_FIDO_Winlink')) {
                    try {
                        $this->winlinkGateway = CM_FIDO_Winlink::gateway($this->callsign);
                        $this->suspendMonitorPane();
                        $this->output .= "\xff\xfb\x00\xff\xfd\x00";
                        if ($this->telnetEcho) {
                            $this->telnetEcho = false;
                            $this->output .= "\xff\xfc\x01";
                        }
                    } catch (RuntimeException $error) {
                        $this->printLine('Winlink CMS gateway is unavailable.');
                    }
                    return;
                }
                $this->connectRemote($argument);
                return;
            case 'BBS':
                $this->mail = true;
                $this->printLine($this->station['node'] . '} Connected to BBS');
                if (!$this->menuEnabled() && !$this->expert) {
                    $this->printLine($this->screenText('Welcome, {CALLER_NAME}, to {BBS_NAME}. Enter ? for BBS commands.'));
                }
                return;
            case 'INFO':
                $this->printInfo();
                return;
            case 'PORTS':
                $rows = [
                    1 => '1 ' . (($this->station['port1_id'] ?? '') ?: 'AX/IP/UDP'),
                    2 => '2 ' . ($this->station['port_id'] ?: 'Telnet Server'),
                ];
                $status = CM_FIDO_KISS_Port_Settings::liveStatus();
                foreach (CM_FIDO_KISS_Port_Settings::ports() as $number => $port) {
                    $running = CM_FIDO_KISS_Port_Status::current($port, $status);
                    $vara = ($port['driver'] ?? '') === 'vara';
                    $rows[$number] = sprintf('%d %s [%s%s]', $number, $port['id'] ?: ($vara ? 'VARA HF' : (in_array($port['driver'] ?? '', ['js8', 'js8net', 'js8modem'], true) ? 'JS8' : 'TCP KISS')),
                        CM_FIDO_KISS_Port_Status::stateLabel($port, $running), !empty($port['listen_only']) ? ', Listen only' : '');
                    if ($vara && isset($running['session_state'])) {
                        $rows[$number] .= sprintf(' %d Hz %s%s%s', $running['vara_bandwidth'], $running['session_state'],
                            $running['peer'] !== '' ? ' ' . $running['peer'] : '', $running['busy'] ? ' (radio busy)' : '');
                    }
                }
                if ($argument === '') {
                    $this->printLine(implode("\n", $rows));
                } elseif (preg_match('/^[1-9][0-9]{0,2}$/D', $argument) && isset($rows[(int) $argument])) {
                    $this->printLine($rows[(int) $argument]);
                } else {
                    $this->printLine('Use PORTS [port].');
                }
                return;
            case 'VERSION':
                $version = $this->interactiveGuide() && class_exists('CM_FIDO_Build')
                    ? CM_FIDO_Build::display() : $this->station['version'];
                $this->printLine('Anything Goes BBS ' . $version);
                return;
        }
        $this->printLine(in_array($command, self::NODE_PENDING, true)
            ? 'This node command is not available on this station.'
            : 'Unknown node command. Enter ? for help.');
    }

    private function serviceEnabled(string $service): bool
    {
        return !class_exists(CM_FIDO_Services::class) || CM_FIDO_Services::allows($service,$this->userId,$this->packetId);
    }

    private function joinChat(string $name): void
    {
        if (!$this->serviceEnabled('chat')) {
            $this->leaveChat();
            $this->printLine('Chat is disabled for this account.');
            return;
        }
        $topic = CM_FIDO_Packet_Chat::topic($name);
        if ($topic === null) {
            $this->printLine('Use a topic of up to 32 printable characters.');
            return;
        }
        $session = $this->chatSession ?: bin2hex(random_bytes(32));
        $actor = CM_FIDO_Packet_Chat::actor($this->userId, $this->packetId);
        if (!CM_FIDO_Packet_Chat::touch($session, $actor, $this->callsign, $topic)) {
            $this->printLine('Chat is temporarily unavailable.');
            return;
        }
        $this->chatSession = $session;
        $this->chatActor = $actor;
        $this->chatTopic = $topic;
        $this->chatSeenUsers = $this->chatDisplay['alerts'] ? $this->chatTopicUsers() : [];
        $this->chatAfter = 0;
        $this->chatNextPresence = time() + 15;
        $topicLabel = $topic === 'general' ? 'General' : $topic;
        if ($this->ansiChat()) {
            $settings = $this->screenSettings('chat');
            if ($settings['artwork'] !== '' && $this->menuEnabled()
                && !$this->splitMonitor() && $this->columns >= 80 && $this->rows >= 25
                && ($art = CM_FIDO_Telnet_Login_Screen::artwork(base64_decode($settings['artwork'], true) ?: '')) !== null) {
                $art = CM_FIDO_Terminal_Screens::substitute($art, ['SCREEN_TITLE' => 'Chat > ' . $topicLabel] + $this->screenValues());
                $art = $this->effectiveDisplay() === 'CP437' ? $art : self::convertDisplayText($art, 'CP437', 'UTF-8');
                if ($this->telnet) { $art = str_replace("\xff", "\xff\xff", $art); }
                $this->output .= "\x1b[2J\x1b[H" . str_replace("\n", "\r\n", $art) . "\x1b[0m"
                    . sprintf("\x1b[%d;1H", $settings['layout']['prompt_row']);
            } else {
                $this->displayHeading(($settings['custom'] ? $this->screenText($settings['title']) : 'Chat') . ' > ' . $topicLabel);
            }
            $this->printLine('/U Users   /T Topics   /B Return   /H Help'
                . (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId) ? '   /SYSOP' : ''));
        } else {
            $this->printLine('Joined ' . $topicLabel . '. Enter /H for chat commands.');
        }
        $this->readChat(true);
    }

    private function dispatchChat(string $line): void
    {
        if (!$this->serviceEnabled('chat')) {
            $this->leaveChat();
            $this->printLine('Chat is disabled for this account.');
            return;
        }
        $line = trim($line);
        if ($line === '') {
            return;
        }
        if (function_exists('iconv') && (!$this->chatDisplay['utf8']
            || ($this->chatDisplay['auto'] && !preg_match('//u', $line)))) {
            $line = @iconv($this->chatCodepage, 'UTF-8', $line) ?: '';
        }
        if ($line === '' || $line[0] !== '/') {
            $error = CM_FIDO_Packet_Chat::send($this->chatActor, $this->callsign, $this->chatTopic, $line);
            if ($error !== null) {
                $this->printLine($error);
            }
            return;
        }
        [$command, $argument] = array_pad(preg_split('/ +/', $line, 2), 2, '');
        $command = strtoupper($command);
        switch ($command) {
            case '/H':
            case '/?':
            case '/HELP':
                $this->printLine('/U topic users, /WHO all users, /T [topic], /S CALL text, /N [name], /Q [QTH]');
                $this->printLine('/P or /LINKS peer status, /K known nodes, /B return to node, /QUIT disconnect');
                $this->printLine('Mapped topics may link to Convers; direct messages require a unique online callsign.');
                $this->printLine('/History minutes, /A join alerts, /C color, /E echo, /ShowNames, /Time');
                $this->printLine('/UTF-8, /Auto, /Codepage CPnnnn, /Keepalive');
                if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $this->printLine('/SYSOP - Chat maintenance commands');
                }
                break;
            case '/A':
            case '/C':
            case '/E':
            case '/SHOWNAMES':
            case '/TIME':
            case '/AUTO':
            case '/UTF-8':
                $setting = match ($command) {
                    '/A' => 'alerts', '/C' => 'color', '/E' => 'echo',
                    '/SHOWNAMES' => 'names', '/TIME' => 'time', '/AUTO' => 'auto', '/UTF-8' => 'utf8',
                };
                if ($setting === 'color' && $this->ansiChat()) {
                    $this->ansiChatColor = !$this->ansiChatColor;
                    $this->printLine('Color ' . ($this->ansiChatColor ? 'on.' : 'off.'));
                    break;
                }
                if ($setting === 'color' && (!$this->telnet || $this->bpqTerm)) {
                    $this->printLine('ANSI color is available in Telnet Chat sessions.');
                    break;
                }
                if ($setting === 'utf8' && !function_exists('iconv')) {
                    $this->printLine('Legacy encoding needs the PHP iconv extension.');
                    break;
                }
                $this->chatDisplay[$setting] = !$this->chatDisplay[$setting];
                if ($setting === 'alerts') {
                    $this->chatSeenUsers = $this->chatTopicUsers();
                }
                $this->printLine(ucfirst($setting) . ($this->chatDisplay[$setting] ? ' on.' : ' off.'));
                break;
            case '/CODEPAGE':
                $codepage = strtoupper($argument);
                if ($argument === '') {
                    $this->printLine('Codepage: ' . $this->chatCodepage);
                } elseif (!preg_match('/^CP[0-9]{3,4}$/D', $codepage) || !function_exists('iconv')
                    || @iconv($codepage, 'UTF-8', 'A') !== 'A') {
                    $this->printLine('Choose a supported codepage such as CP1252.');
                } else {
                    $this->chatCodepage = $codepage;
                    $this->printLine('Codepage: ' . $this->chatCodepage);
                }
                break;
            case '/KEEPALIVE':
                $this->chatKeepaliveAt = $this->chatKeepaliveAt ? 0 : time() + 600;
                $this->printLine($this->chatKeepaliveAt ? 'Terminal keepalive on.' : 'Terminal keepalive off.');
                break;
            case '/HISTORY':
                if (!ctype_digit($argument) || (int) $argument < 1 || (int) $argument > 60) {
                    $this->printLine('Use /History minutes (1-60).');
                    break;
                }
                $messages = CM_FIDO_Packet_Chat::messages($this->chatActor, $this->chatTopic, 0, true, (int) $argument);
                if (!$messages) {
                    $this->printLine('No recent messages.');
                }
                foreach ($messages as $entry) {
                    $this->printChatMessage($entry);
                }
                break;
            case '/P':
            case '/LINKS':
            case '/K':
                $this->showChatLinks($command === '/K');
                break;
            case '/SYSOP':
                $this->printLine(CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)
                    ? "Chat sysop commands:\n/P - Peer status\n/K - Known nodes\n/F - Retry outbound Chat links" : 'Sysop access required.');
                break;
            case '/F':
                $this->printLine(CM_FIDO_Packet_Sysop::retryChat($this->userId));
                break;
            case '/N':
            case '/Q':
                $field = $command === '/N' ? 'name' : 'qth';
                if ($argument !== '' && !CM_FIDO_Packet_Chat::setProfileField($this->chatActor, $field, $argument)) {
                    $this->printLine('Use a single name of up to 48 bytes or a QTH of up to 96 bytes.');
                    break;
                }
                $profile = CM_FIDO_Packet_Chat::profile($this->chatActor);
                $this->printLine(($field === 'name' ? 'Name: ' : 'QTH: ') . ($profile[$field] ?: '(unset)'));
                break;
            case '/WHO':
            case '/U':
                $names = [];
                foreach (CM_FIDO_Packet_Chat::presence() as $entry) {
                    if ($command === '/WHO' || $entry['topic'] === $this->chatTopic) {
                        $identity = $entry['remote_identity'] ?: trim(($entry['name'] ?? '') . ' ' . ($entry['qth'] ?? ''));
                        $names[] = $entry['label'] . ($command === '/WHO'
                            ? ' [' . $entry['topic'] . ']' . ($identity !== '' ? ' ' . $identity : '') : '');
                    }
                }
                $this->printLine('Online: ' . implode(', ', $names));
                break;
            case '/T':
                if ($argument !== '') {
                    $this->joinChat($argument);
                    break;
                }
                $topics = array_column(CM_FIDO_Packet_Chat::presence(), 'topic');
                $this->printLine('Topics: ' . implode(', ', array_unique(array_merge(['general'], $topics))));
                break;
            case '/MSG':
            case '/S':
                [$call, $body] = array_pad(preg_split('/ +/', trim($argument), 2), 2, '');
                $recipients = [];
                foreach (CM_FIDO_Packet_Chat::presence() as $entry) {
                    if (strcasecmp($entry['label'], $call) === 0) {
                        $recipients[$entry['actor']] = true;
                    }
                }
                if (count($recipients) !== 1) {
                    $this->printLine('Enter one online callsign. Use /S CALL text.');
                    break;
                }
                $error = CM_FIDO_Packet_Chat::send($this->chatActor, $this->callsign, $this->chatTopic, $body, (string) array_key_first($recipients));
                if ($error !== null) {
                    $this->printLine($error);
                }
                break;
            case '/B':
                $this->leaveChat();
                break;
            case '/QUIT':
                $this->leaveChat();
                $this->printLine('73');
                $this->closing = true;
                break;
            default:
                $this->printLine('Unknown chat command. Enter /H for help.');
        }
    }

    private function showChatLinks(bool $nodesOnly): void
    {
        $links = CM_FIDO_Packet_Chat::linkStatus((string) ($this->station['status_path'] ?? ''));
        if ($links === null) {
            $this->printLine('Chat link status is unavailable.');
            return;
        }
        $shown = false;
        foreach ($links as $peer => $link) {
            if ($nodesOnly) {
                foreach ($link['nodes'] as $node => $alias) {
                    $this->printLine("$alias:$node via $peer");
                    $shown = true;
                }
            } else {
                $via = ($link['via'] ?? $peer) !== $peer ? ' via ' . $link['via'] : '';
                $line = "$peer {$link['direction']} {$link['transport']}$via - {$link['stage']}";
                $this->printLine($line . ($link['last_failure'] !== '' ? ' (last: ' . $link['last_failure'] . ')' : ''));
                $shown = true;
            }
        }
        if (!$shown) {
            $this->printLine($nodesOnly ? 'No remote Chat nodes known.' : 'No Chat peers configured.');
        }
    }

    private function readChat(bool $recent = false): void
    {
        $this->chatNextPoll = time() + 2;
        $messages = CM_FIDO_Packet_Chat::messages($this->chatActor, $this->chatTopic, $this->chatAfter, $recent);
        $shown = false;
        foreach ($messages as $entry) {
            if ($this->chatDisplay['echo'] || ($entry['sender'] ?? '') !== $this->chatActor) {
                if (!$shown && !$recent) {
                    $this->clearChatInput();
                }
                $this->printChatMessage($entry);
                $shown = true;
            }
            $this->chatAfter = (int) $entry['id'];
        }
        if (($this->ansiChat() ? $shown : $messages) && !$recent) {
            $this->prompt();
        }
    }

    private function chatTopicUsers(): array
    {
        $users = [];
        foreach (CM_FIDO_Packet_Chat::presence() as $entry) {
            if ($entry['topic'] === $this->chatTopic && $entry['actor'] !== $this->chatActor) {
                $users[$entry['actor']] = $entry['label'];
            }
        }
        return $users;
    }

    private function printChatMessage(array $entry): void
    {
        $label = $entry['label'];
        if ($this->chatDisplay['names']) {
            foreach (CM_FIDO_Packet_Chat::presence() as $member) {
                if ($member['actor'] !== $entry['sender']) {
                    continue;
                }
                $identity = explode(' ', (string) ($member['remote_identity'] ?? ''), 2);
                $name = ($member['name'] ?? '') ?: $identity[0];
                if ($name !== '' && strcasecmp($name, $label) !== 0) {
                    $label .= ' (' . $name . ')';
                }
                break;
            }
        }
        $time = $this->chatDisplay['time'] ? gmdate('H:i:s', (int) $entry['sent']) . ' UTC ' : '';
        $prefix = $time . (empty($entry['direct']) ? '' : '[Direct] ');
        if ($this->ansiChat() && $this->chatDisplay['utf8']) {
            $color = $this->ansiChatColor ? (empty($entry['direct']) ? "\x1b[36m" : "\x1b[33m") : '';
            $this->output .= $this->encodeDisplay(self::cleanOutput(str_replace(["\r", "\n"], ' ', $prefix)))
                . $color
                . $this->encodeDisplay(self::cleanOutput(str_replace(["\r", "\n"], ' ', $label)))
                . ($color === '' ? '' : "\x1b[0m");
            $this->printLine(': ' . $entry['body']);
            return;
        }
        $text = $prefix . $label . ': ' . $entry['body'];
        if (!$this->chatDisplay['utf8'] && function_exists('iconv')) {
            $text = @iconv('UTF-8', $this->chatCodepage . '//TRANSLIT', $text) ?: $text;
            if ($this->telnet) {
                $text = str_replace("\xff", "\xff\xff", $text);
            }
        }
        // Emit only locally selected ANSI control codes, never received escapes.
        $color = $this->chatDisplay['color'] && $this->telnet && !$this->bpqTerm;
        if ($color) {
            $this->output .= "\x1b[36m";
        }
        $this->printLine($text, false);
        if ($color) {
            $this->output .= "\x1b[0m";
        }
    }

    private function ansiChat(): bool
    {
        return $this->chatSession !== '' && $this->ansiDisplay();
    }

    private function clearChatInput(): void
    {
        if ($this->ansiChat() && $this->ansiChatPrompt) {
            $this->output .= "\r\x1b[2K";
            $this->ansiChatPrompt = false;
        }
    }

    private function flushChatInput(): void
    {
        if ($this->chatInputChanged) {
            $this->chatInputChanged = false;
            $this->redrawChatInput();
        }
    }

    private function redrawChatInput(): void
    {
        $this->clearChatInput();
        $this->output .= 'CHAT> ';
        $this->ansiChatPrompt = true;
        if ($this->web || $this->line === '') {
            return;
        }
        $width = $this->columns - 7;
        if ($this->effectiveDisplay() === 'CP437') {
            $visible = substr($this->line, -$width);
            $this->output .= $this->telnet ? str_replace("\xff", "\xff\xff", $visible) : $visible;
            return;
        }

        // Input may end in an incomplete UTF-8 character when a socket read splits it.
        $line = $this->line;
        for ($end = strlen($line); $end > 0 && !preg_match('//u', $line); $end--) {
            $line = substr($line, 0, -1);
        }
        preg_match_all('/\X/u', $line, $characters);
        $visible = [];
        foreach (array_reverse($characters[0]) as $character) {
            $width -= function_exists('mb_strwidth') ? max(1, mb_strwidth($character, 'UTF-8')) : 1;
            if ($width < 0) {
                break;
            }
            $visible[] = $character;
        }
        $this->output .= implode('', array_reverse($visible));
    }

    private function leaveChat(): void
    {
        if ($this->chatSession !== '') {
            $this->ansiChatPrompt = false;
            CM_FIDO_Packet_Chat::leave($this->chatSession);
            $this->chatSession = '';
        }
    }

    private function fidoOwner(): ?array
    {
        $owner = CM_FIDO_Messages::mailbox_owner($this->userId, $this->packetId, $this->terminalCaller && $this->pendingCaller);
        return $owner && $owner['user_id'] === $this->userId ? $owner : null;
    }

    private function openFido(): void
    {
        if (!$this->fidoOwner()) {
            $this->printLine('FidoNet mailbox unavailable. Reconnect and sign in again.');
            return;
        }
        $this->fido = true;
        $this->netmailAuditMailbox = null;
        $this->netmailBefore = PHP_INT_MAX;
        $this->fidoArea = $this->echoAreaAfter = '';
        $this->echoZone = -1;
        $this->queueAfter = 0;
        $this->printLine('FidoNet netmail and echomail. Enter ? for commands.');
    }

    private function dispatchFido(string $command, string $argument): void
    {
        if ($command === 'NODE') {
            $this->fido = false;
            return;
        }
        if ($this->pendingCaller && in_array($command, ['S', 'REPLY', 'SUBSCRIBE', 'UNSUBSCRIBE'], true)) {
            $this->printLine('FidoNet mail is read-only while your application is pending.');
            return;
        }
        $owner = $this->fidoOwner();
        if (!$owner) {
            $this->fido = false;
            $this->printLine('FidoNet mailbox unavailable. Reconnect and sign in again.');
            return;
        }
        switch ($command) {
            case '':
                return;
            case '?':
            case 'HELP':
                $this->printScreenHelp();
                $this->printLine('NETMAIL - Open inbox; AREAS [MORE] - List echomail areas; AREA tag - Select area');
                $this->printLine('L - List next 20; R n - Read; QWK - Offline mail; NODE - Return to node; BYE - Log off');
                $this->printLine('ANSI area lists: number, * unread, sender, UTC date/time, subject when space permits');
                if ($this->fileCaller()) {
                    $this->printLine('FILES - Browse the caller file catalog');
                }
                if ($this->pendingCaller) {
                    $this->printLine('Approval pending. Netmail and echomail are read-only.');
                } else {
                    $this->printLine('SUBSCRIBE / UNSUBSCRIBE - Change selected area subscription');
                    $this->printLine('S - Send or post; REPLY n - Reply');
                }
                if (user_can($owner['user_id'], 'manage_options')) {
                    $this->printLine('QUEUE [MORE] - List queued and undelivered netmail');
                    $this->printLine('ALL - View all local netmail; MB login, #id, or @call - View a user mailbox (read-only)');
                }
                return;
            case 'QUEUE':
                $this->showFidoQueue($owner['user_id'], $argument);
                return;
            case 'ALL':
            case 'MB':
                $this->openFidoAudit($owner['user_id'], $command, $argument);
                return;
            case 'NETMAIL':
                $this->netmailAuditMailbox = null;
                $this->fidoArea = '';
                $this->netmailBefore = PHP_INT_MAX;
                $this->printLine('Netmail inbox. Use L to list messages.');
                return;
            case 'AREAS':
                $more = strcasecmp($argument, 'MORE') === 0;
                if (!$more) {
                    $this->echoAreaAfter = '';
                    $this->echoZone = preg_match('/^ZONE ([0-9]{1,5})$/iD',$argument,$match) ? (int)$match[1] : -1;
                }
                $graphical = $this->menuEnabled();
                $rows = CM_FIDO_EchoMail::terminal_areas($owner, $this->echoAreaAfter, $graphical ? 21 : 20, $graphical, $this->echoZone);
                if ($graphical) {
                    $choices = [];
                    foreach (array_slice($rows, 0, 20) as $row) {
                        $tag = (string) $row->area_tag;
                        $choices[] = [$tag . (!empty($row->subscribed) ? ' [S]' : ''), 'AREA ' . $tag, (int) $row->unread, (int) $row->total];
                        $this->echoAreaAfter = $tag;
                    }
                    $this->openAreaMenu($this->echoZone < 0 ? 'FidoNet > Echomail Areas' : 'Echomail > '.CM_FIDO_Menu_Standard::label($this->echoZone), $choices, $more, count($rows) > 20, true, 'echo_areas');
                    return;
                }
                foreach ($rows as $row) {
                    $this->printLine($row->area_tag . '  ' . ($row->subscribed ? '[Subscribed] ' : '') . $row->display_name);
                    $this->echoAreaAfter = (string) $row->area_tag;
                }
                if (!$rows) {
                    $this->printLine('No more echomail areas.');
                } elseif (count($rows) === 20) {
                    $this->printLine('Use AREAS MORE for the next page.');
                }
                return;
            case 'AREA':
                $area = CM_FIDO_EchoMail::terminal_area($argument, $owner);
                if (!$area) {
                    $this->printLine('Echomail area unavailable. Use AREAS to list enabled areas.');
                    return;
                }
                $this->netmailAuditMailbox = null;
                $this->fidoArea = (string) $area->area_tag;
                $this->echoBefore = PHP_INT_MAX;
                $this->printLine('Echomail area ' . $this->fidoArea . '. Use L to list messages.');
                return;
            case 'SUBSCRIBE':
            case 'UNSUBSCRIBE':
                $area = CM_FIDO_EchoMail::terminal_area($this->fidoArea, $owner);
                if (!$area) {
                    $this->printLine('Select an enabled echomail area first.');
                } else {
                    $subscribe = $command === 'SUBSCRIBE';
                    $result = CM_FIDO_EchoMail::terminal_subscribe($owner, $area, $subscribe);
                    $this->printLine($result ? ($subscribe ? 'Subscribed.' : 'Unsubscribed.') : 'Could not update the subscription.');
                }
                return;
            case 'L':
                if ($this->fidoArea !== '') {
                    $this->dispatchFidoEcho($owner, $command, $argument);
                    return;
                }
                $rows = $this->netmailAuditMailbox === null
                    ? CM_FIDO_Messages::terminal_inbox($owner, $this->netmailBefore)
                    : CM_FIDO_Messages::terminal_audit_inbox($owner['user_id'], $this->netmailAuditMailbox, $this->netmailBefore);
                if ($rows === null) {
                    $this->printLine('Sysop mailbox unavailable. Use NETMAIL to return to your inbox.');
                    return;
                }
                foreach ($rows as $row) {
                    $recipient = $this->netmailAuditMailbox !== null ? ' -> ' . $row->to_name : '';
                    $this->printLine($row->id . '  ' . CM_FIDO_Packed_Message::origin_time($row->ftn_date) . '  ' . $row->from_name . $recipient . '  ' . $row->subject);
                    $this->netmailBefore = (int) $row->id;
                }
                if (!$rows) {
                    $this->printLine('No more netmail. NETMAIL returns to your inbox.');
                }
                return;
            case 'R':
            case 'REPLY':
                if ($this->fidoArea !== '') {
                    $this->dispatchFidoEcho($owner, $command, $argument);
                    return;
                }
                if ($command === 'REPLY' && $this->netmailAuditMailbox !== null) {
                    $this->printLine('Sysop mailbox views are read-only. Use NETMAIL to return to your inbox.');
                    return;
                }
                $message = null;
                if (ctype_digit($argument)) {
                    $message = $this->netmailAuditMailbox === null
                        ? CM_FIDO_Messages::terminal_message($owner, (int) $argument)
                        : CM_FIDO_Messages::terminal_audit_message($owner['user_id'], $this->netmailAuditMailbox, (int) $argument);
                }
                if (!$message) {
                    $this->printLine('Netmail message unavailable.');
                    return;
                }
                if ($command === 'R') {
                    $heading = 'From: ' . $message->from_name . '  ' . $message->origin_address;
                    if ($this->netmailAuditMailbox !== null) {
                        $heading .= "\nTo: " . $message->to_name;
                    }
                    $heading .= "\nOrigin date: " . CM_FIDO_Packed_Message::origin_time($message->ftn_date);
                    $heading .= "\nSubject: " . $message->subject;
                    $this->printFidoBody($heading, $message);
                    return;
                }
                // Fall through to the shared draft entry point.
            case 'S':
                if ($this->fidoArea !== '') {
                    $this->dispatchFidoEcho($owner, $command, $argument);
                    return;
                }
                if ($this->netmailAuditMailbox !== null) {
                    $this->printLine('Sysop mailbox views are read-only. Use NETMAIL to return to your inbox.');
                    return;
                }
                $reply = $message ?? null;
                if ($reply && CM_FIDO_Messages::canonical_aka((string) $reply->origin_address) === null) {
                    $this->printLine('The sender has no usable FTN address.');
                    return;
                }
                $this->draft = [
                    'fido' => true,
                    'stage' => CM_FIDO_Messages::terminal_sender_name($owner) === '' ? 'name' : ($reply ? 'subject' : 'address'),
                    'address' => (string) ($reply->origin_address ?? ''),
                    'recipient' => (string) ($reply->from_name ?? ''),
                    'subject' => $reply ? CM_FIDO_Messages::reply_subject((string) $reply->subject) : '',
                    'body' => '',
                    'reply' => $reply,
                ];
                $this->composePrompt();
                return;
            default:
                $this->printLine('Unknown FidoNet command. Enter ? for help.');
        }
    }

    private function openFidoAudit(int $actor, string $command, string $argument): void
    {
        if ($actor < 1 || !user_can($actor, 'manage_options')) {
            $this->printLine('Sysop access required.');
            return;
        }
        $mailbox = [];
        $label = 'All local netmail';
        if ($command === 'MB') {
            if ($argument === '') {
                $this->printLine('Use MB login, MB #id, or MB @callsign.');
                return;
            }
            if (preg_match('/^@([A-Z0-9]{1,6})$/iD', $argument, $call)) {
                $callsign = strtoupper($call[1]);
                $claim = CM_FIDO_Packet_Users::resolve_personal_recipient($callsign);
                if ($claim['status'] === 'approved') {
                    $mailbox = CM_FIDO_Messages::mailbox_owner((int) $claim['user_id'], 0);
                } elseif ($claim['status'] === 'unmapped') {
                    $identity = CM_FIDO_BPQ_Import::find_identity($callsign);
                    $mailbox = $identity ? CM_FIDO_Messages::mailbox_owner(0, (int) $identity->id) : null;
                } else {
                    $mailbox = null;
                }
                $label = 'Netmail mailbox for ' . $callsign;
            } else {
                $user = preg_match('/^#[1-9][0-9]*$/D', $argument)
                    ? get_userdata((int) substr($argument, 1))
                    : get_user_by('login', $argument);
                $mailbox = $user ? CM_FIDO_Messages::mailbox_owner((int) $user->ID, 0) : null;
                $label = $user ? 'Netmail mailbox for ' . $user->user_login : '';
            }
            if ($mailbox === null) {
                $this->printLine('User mailbox unavailable.');
                return;
            }
        } elseif ($argument !== '') {
            $this->printLine('Use ALL to open all local netmail.');
            return;
        }
        $this->fidoArea = '';
        $this->netmailAuditMailbox = $mailbox;
        $this->netmailBefore = PHP_INT_MAX;
        $this->printLine($label . ' (read-only). Use L to list, R n to read, or NETMAIL to return to your inbox.');
    }

    private function showFidoQueue(int $userId, string $argument): void
    {
        if (strcasecmp($argument, 'MORE') !== 0) {
            $this->queueAfter = 0;
        }
        $rows = CM_FIDO_Messages::terminal_queue($userId, $this->queueAfter);
        if ($rows === null) {
            $this->printLine('Sysop access required.');
            return;
        }
        foreach ($rows as $row) {
            $this->queueAfter = (int) $row->id;
            $created = strtotime($row->created_at . ' UTC');
            $age = $created === false ? 'unknown age' : human_time_diff($created, time()) . ' old';
            $this->printLine($row->id . '  ' . $row->recipient_address . '  ' . $row->status . '  ' . $age);
            if ($row->last_error !== '') {
                $this->printLine('  Last error: ' . wp_check_invalid_utf8(substr((string) $row->last_error, 0, 240), true));
            }
        }
        if (!$rows) {
            $this->printLine('No more queued or undelivered netmail.');
        } elseif (count($rows) === 20) {
            $this->printLine('Use QUEUE MORE for the next page.');
        }
    }

    private function dispatchFidoEcho(array $owner, string $command, string $argument): void
    {
        $area = CM_FIDO_EchoMail::terminal_area($this->fidoArea, $owner);
        if (!$area) {
            $this->printLine('Echomail area unavailable. Select another area or enter NETMAIL.');
            return;
        }
        if ($command === 'L') {
            $rows = CM_FIDO_EchoMail::terminal_messages($owner, $area, $this->echoBefore);
            foreach ($rows as $row) {
                $this->echoBefore = (int) $row->message_number;
                $this->printLine(($row->unread ? '* ' : '  ') . $row->message_number . '  ' . CM_FIDO_Packed_Message::origin_time($row->ftn_date) . '  ' . $row->author_name . '  ' . $row->subject);
            }
            if (!$rows) {
                $this->printLine('No more messages. Select the area again to start from its newest posts.');
            }
            return;
        }

        $message = null;
        if ($command === 'R' || $command === 'REPLY') {
            $message = ctype_digit($argument)
                ? CM_FIDO_EchoMail::terminal_message($owner, $area, (int) $argument, $command === 'R' && !$this->pendingCaller) : null;
            if (!$message) {
                $this->printLine('Echomail message unavailable.');
                return;
            }
        }
        if ($command === 'R') {
            $this->printFidoBody('From: ' . $message->author_name . '  ' . $message->origin_address
                . "\nOrigin date: " . CM_FIDO_Packed_Message::origin_time($message->ftn_date)
                . "\nSubject: " . $message->subject, $message);
            return;
        }
        if (!CM_FIDO_EchoMail::terminal_can_post($owner, $area)) {
            $this->printLine('Subscribe to this echomail area before posting.');
            return;
        }
        $this->draft = [
            'fido' => true,
            'echo_area' => (string) $area->area_tag,
            'stage' => CM_FIDO_Messages::terminal_sender_name($owner) === '' ? 'name' : 'subject',
            'subject' => $message ? CM_FIDO_Messages::reply_subject((string) $message->subject) : '',
            'body' => '',
            'reply' => $message,
        ];
        $this->composePrompt();
    }

    private function printFidoBody(string $heading, object $message): void
    {
        $this->printMailResult('R', [
            'heading' => $heading, 'body' => (string) $message->body,
            'ansi_source' => $message->ansi_source ?? null, 'unverified' => !empty($message->is_unverified),
        ]);
    }

    private function packetProfile(): ?object
    {
        if ($this->pendingCaller) return null;
        if ($this->userId) return CM_FIDO_Packet_Users::terminal_profile($this->userId);
        return $this->packetId ? (CM_FIDO_Terminal_Callers::packetSender($this->packetId)['profile'] ?? null) : null;
    }

    private function nativePacketId(): int
    {
        return !$this->userId && $this->packetProfile() ? $this->packetId : 0;
    }

    private function usesLocalCallerMailbox(): bool
    {
        return $this->terminalCaller && !$this->packetProfile();
    }

    private function dispatchMail(string $command, string $argument): void
    {
        if ($command === 'BLOG') {
            foreach ($this->blogCommand($argument, 0) as $entry) {
                $this->printLine($entry);
            }
            return;
        }
        if ($command === 'AREAS' && $this->menuEnabled()
            && ($argument === '' || strcasecmp($argument, 'MORE') === 0)) {
            $more = $argument !== '';
            $tags = CM_FIDO_Packet_Terminal_Data::bulletinAreaChoices(
                $this->userId, $this->userId ? 0 : $this->packetId, $more ? $this->bulletinAreaAfter : ''
            );
            $choices = [];
            foreach (array_slice($tags, 0, 20) as $row) {
                $tag = (string) $row->area_tag;
                $choices[] = [$tag, 'AREA ' . $tag, $row->unread === null ? null : (int) $row->unread, (int) $row->total];
                $this->bulletinAreaAfter = $tag;
            }
            $this->openAreaMenu('Packet BBS > Bulletin Areas', $choices, $more, count($tags) > 20, true, 'bulletin_areas');
            return;
        }
        if ($this->terminalCaller && $command === 'SP' && strcasecmp($argument, 'SYSOP') === 0) {
            $this->draft = ['caller_sysop' => true, 'subject' => '', 'body' => '', 'stage' => 'subject'];
            $this->composePrompt();
            return;
        }
        if ($this->terminalCaller && $command === 'SYSOPMAIL') {
            $command = $argument === '' ? 'LP' : 'RP';
            $this->printMailResult($command, CM_FIDO_Packet_Terminal_Data::mail(0, $command, $argument, '', $this->packetId) ?? 'Use SYSOPMAIL or SYSOPMAIL number.');
            return;
        }
        if (in_array($command, ['?', 'HELP'], true)) {
            $this->printLine('BLOG HELP - Read or publish MICROBLOG posts.');
        }
        $nativeSender = $this->nativePacketId();
        $radioPort = $this->packet ? (int)($this->station['mail_access_port'] ?? 0) : null;
        if ($this->usesLocalCallerMailbox()) {
            if (in_array($command, ['?', 'HELP'], true)) {
                $this->printLine('AREAS / AREA tag / AREA -, L [number or range], R number, LP / RP number, SP SYSOP, SYSOPMAIL [number], QWK, NODE, BYE');
                if ($this->hasBbsDirectory()) {
                    $this->printLine(CM_FIDO_Native_Help::BBS_DIRECTORY);
                }
                return;
            }
            if ($command === 'NODE') {
                $this->mail = false;
                return;
            }
            if ($command === 'AREA') {
                $this->printLine(CM_FIDO_Packet_Terminal_Data::area(0, $argument, $this->bulletinArea, $this->packetId));
                return;
            }
            $result = CM_FIDO_Packet_Terminal_Data::mail($this->userId, $command, $argument, $this->bulletinArea, $this->packetId);
            $this->printMailResult($command, $result ?? 'This mailbox supports reading and local personal mail to SYSOP. Use SP SYSOP.');
            return;
        }
        if (in_array($command, ['ST', 'LT', 'LD', 'RT', 'DT', 'D'], true)
            && CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)
            && user_can($this->userId, 'manage_options')) {
            $id = ctype_digit($argument) ? (int) $argument : 0;
            if ($command === 'ST') {
                if (!preg_match('/^([A-Z0-9]{1,12})\s*@\s*([A-Z0-9.-]{1,40})$/iD', $argument, $destination)) {
                    $this->printLine('Usage: ST postal-code@NTS-route');
                    return;
                }
                $this->draft = ['nts' => true, 'recipient' => $destination[1] . '@' . $destination[2],
                    'subject' => '', 'body' => '', 'stage' => 'subject'];
                $this->composePrompt();
            } elseif ($command === 'D' || $command === 'DT') {
                $state = $command === 'D' ? 'delivered' : 'local_delivery';
                $this->printLine($id && CM_FIDO_Packet_NTS::disposition($id, $this->userId, $state)
                    ? 'Traffic updated.' : 'Message unavailable or ineligible for this action.');
            } elseif ($command === 'RT') {
                $row = $id ? (CM_FIDO_Packet_NTS::rows($id)[0] ?? null) : null;
                $this->printLine($row ? $row->subject . "\n" . $row->raw_message : 'Traffic message unavailable.');
            } else {
                foreach (CM_FIDO_Packet_NTS::rows() as $row) {
                    if ($command === 'LT' || $row->state === 'delivered') {
                        $this->printLine('#' . $row->id . ' ' . ($row->relay_state ?? $row->state) . ' ' . $row->subject);
                    }
                }
            }
            return;
        }
        switch ($command) {
            case '':
                return;
            case '?':
            case 'HELP':
                $this->printScreenHelp();
                $this->printLine(implode("\n", CM_FIDO_Native_Help::MAIL_HELP));
                if ($this->fileCaller()) {
                    $this->printLine('FILES - Browse the caller file catalog');
                }
                if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $this->printLine(CM_FIDO_Packet_Terminal_Data::sysopHelp());
                    if (function_exists('user_can') && user_can($this->userId, 'manage_options')) {
                        $this->printLine('ST postal-code@NTS-route, LT, LD, RT n, DT n (accept delivery), D n (mark delivered)');
                    }
                }
                return;
            case 'A':
                $this->output = '';
                return;
            case 'NODE':
                $this->mail = false;
                $this->whitePagesResults = [];
                return;
            case 'INFO':
                $this->printInfo();
                return;
            case 'X':
                $this->expert = !$this->expert;
                if ($this->interactiveGuide() && !$this->recordPromptOnly && class_exists(CM_FIDO_Services::class)) {
                    CM_FIDO_Caller_Settings::save($this->userId,$this->packetId,['help'=>$this->expert?'expert':'normal']);
                }
                if ($this->interactiveGuide() && !$this->expert) {
                    $this->menuMode = ($this->callerPreferences()['menus'] ?? 'menu') === 'menu';
                }
                $this->printLine($this->expert ? 'Expert mode on.' : 'Expert mode off.');
                if ($this->automaticMenuEnabled()) {
                    $this->openMenu(true);
                }
                return;
            case 'K':
            case 'KM':
                $this->printLine($this->bulletinArea !== '' ? 'Use AREA - before deleting personal mail.'
                    : CM_FIDO_Packet_Users::terminal_kill_personal($this->userId, $argument, $command === 'KM', $nativeSender));
                return;
            case 'N':
            case 'NAME':
            case 'Q':
            case 'QTH':
            case 'ZIP':
                $field = ['N' => 'NAME', 'Q' => 'QTH'][$command] ?? $command;
                $this->printLine(CM_FIDO_Caller_Settings::terminal_profile($this->userId, $this->packetId, $field, $argument));
                return;
            case 'AREA':
                $this->printLine(CM_FIDO_Packet_Terminal_Data::area($this->userId, $argument, $this->bulletinArea, $nativeSender));
                return;
            case 'HOMEBBS':
                $this->printLine(CM_FIDO_Caller_Settings::terminal_profile($this->userId, $this->packetId, $command, $argument));
                return;
            case 'WP':
                $this->searchWhitePages($argument);
                return;
            case 'SWP':
                if (!$this->packetProfile()) {
                    $this->printLine('Sign in as an approved packet caller.');
                    return;
                }
                $match = preg_match('/^[1-9][0-9]?$/D', $argument)
                    ? ($this->whitePagesResults[(int) $argument - 1] ?? null) : null;
                if ($match === null) {
                    $this->printLine('Use SWP with a line number from your latest WP search.');
                    return;
                }
                $command = 'SP';
                $argument = $match['callsign'] . '@' . $match['home_bbs'];
                // Use the same address parsing and send permissions as SP.
                // Fall through to the shared packet draft entry point.
            case 'S':
            case 'SP':
            case 'SB':
            case 'SR':
            case 'SRP':
            case 'REPLY':
                $draft = CM_FIDO_Packet_Terminal_Data::draft($this->userId, $command, $argument, $this->bulletinArea, $nativeSender, $radioPort);
                if (!is_array($draft)) {
                    $this->printLine($draft);
                    return;
                }
                if ($nativeSender) $draft['packet_author'] = $this->packetId;
                $this->draft = $draft;
                $target = $draft['area'] !== '' ? $draft['area'] : $draft['recipient'];
                $this->printLine($target !== '' ? 'Compose to ' . $target . ($draft['route'] !== '' ? '@' . $draft['route'] : '') : 'Compose personal mail');
                if ($draft['subject'] !== '') {
                    $this->printLine('Subject: ' . $draft['subject']);
                }
                $this->composePrompt();
                return;
            case 'CMSPASS':
                $this->printLine('Set your Winlink credential in the WordPress Packet profile.');
                return;
            case 'POLLRMS':
                $this->printLine($this->callsign !== '' && class_exists('CM_FIDO_Winlink')
                    ? CM_FIDO_Winlink::pollStatus($this->callsign) : 'Sign in to view RMS polling status.');
                return;
        }
        $sysop = CM_FIDO_Packet_Terminal_Data::sysop($this->userId, $command, $argument, $this->bulletinArea);
        if ($sysop !== null) {
            $this->printLine($sysop);
            return;
        }
        $result = CM_FIDO_Packet_Terminal_Data::mail($this->userId, $command, $argument, $this->bulletinArea, $nativeSender, (bool)$nativeSender, $radioPort);
        if ($result !== null) {
            $this->printMailResult($command, $result);
            return;
        }
        $listCommand = preg_match('/^L[RM<>@LNYHKF$DBPTC]*$/D', $command) === 1;
        $this->printLine($listCommand || in_array($command, self::MAIL_PENDING, true)
            ? 'This BBS command is unavailable in the guest terminal.'
            : 'Unknown BBS command. Enter ? for help.');
    }

    private function hasBbsDirectory(): bool
    {
        return $this->interactiveGuide() && class_exists(CM_FIDO_BBS_Directory::class) && CM_FIDO_BBS_Directory::enabled();
    }

    private function searchBbsDirectory(string $argument): void
    {
        if ($this->pendingCaller || ($this->userId <= 0 && $this->packetId <= 0)) {
            $this->printLine('Sign in as an approved caller to search the World BBS Directory.');
            return;
        }
        if (!$this->hasBbsDirectory()) {
            $this->printLine('World BBS Directory is unavailable.');
            return;
        }
        $page = 1;
        if (preg_match('/\A(.+?) +(\d+)\z/', $argument, $parts)) {
            $argument = $parts[1];
            $page = max(1, (int) $parts[2]);
        }
        $query = preg_replace('/ +/', ' ', trim($argument));
        if ($query === '' || strlen($query) > 100) {
            $this->printLine(CM_FIDO_Native_Help::BBS_DIRECTORY);
            $this->printLine('Examples: BBSLIST F1OYP or BBSLIST United States');
            return;
        }

        $issue = CM_FIDO_BBS_Directory::active();
        if (!$issue) {
            $this->printLine('No published F1OYP issue is available.');
            return;
        }
        $matches = CM_FIDO_BBS_Directory::search($issue, $query);
        if (!$matches) {
            $this->printLine('No World BBS Directory matches.');
            return;
        }

        $perPage = 8;
        $pages = (int) ceil(count($matches) / $perPage);
        $page = min($page, $pages);
        $edition = (int) $issue['edition'];
        $this->printLine(sprintf('F1OYP %04d-%02d (%s) | Page %d of %d | %d matches',
            intdiv($edition, 100), $edition % 100, $issue['bid'], $page, $pages, count($matches)));
        foreach (array_slice($matches, ($page - 1) * $perPage, $perPage, true) as $key => $lines) {
            [$country, $call] = explode('|', $key, 2);
            $this->printLine($call . ' - ' . $country);
            foreach ($lines as $line) {
                $this->printLine(wordwrap('  ' . $line, max(16, $this->columns - 1)));
            }
        }
        if ($page < $pages) {
            $this->printLine('Next page: BBSLIST ' . $query . ' ' . ($page + 1));
        }
    }

    private function searchWhitePages(string $argument): void
    {
        $this->whitePagesResults = [];
        if (!$this->packetProfile()) {
            $this->printLine('Sign in as an approved packet caller.');
            return;
        }
        $query = sanitize_text_field($argument);
        if ($query === '' || strlen($query) > 128) {
            $this->printLine('Use WP name or WP callsign (up to 128 bytes).');
            return;
        }
        $rows = CM_FIDO_Packet_White_Pages::terminal_lookup($query);
        if ($rows === null) {
            $this->printLine('White Pages are temporarily unavailable.');
            return;
        }
        if ($rows === []) {
            $this->printLine('No White Pages matches.');
            return;
        }
        $this->whitePagesResults = array_slice($rows, 0, 50);
        $this->printLine('Line  Callsign  Name  Home BBS');
        foreach ($this->whitePagesResults as $index => $row) {
            $this->printLine(sprintf('%4d  %-8s  %s  %s', $index + 1, $row['callsign'], $row['name'] ?: '-', $row['home_bbs']));
        }
        if (count($rows) > 50) {
            $this->printLine('Showing the first 50 matches. Narrow your search for more specific results.');
        }
        $this->printLine('Use SWP line to start personal mail to a result.');
    }

    private function composePrompt(): void
    {
        if (!empty($this->draft['fido']) && $this->draft['stage'] !== 'body') {
            $this->output .= match ($this->draft['stage']) {
                'name' => 'Full Name: ',
                'address' => 'Destination FTN address: ',
                'recipient' => 'To name: ',
                'subject' => $this->draft['subject'] === '' ? 'Subject: ' : 'Subject [' . self::cleanOutput($this->draft['subject']) . ']: ',
            };
        } elseif ($this->draft['stage'] === 'recipient') {
            $this->output .= 'To (CALL or CALL@ROUTE): ';
        } elseif ($this->draft['stage'] === 'subject') {
            $this->output .= 'Subject: ';
        } else {
            if (($this->callerPreferences()['quote'] ?? 'on') === 'off' && isset($this->draft['quote'])) {
                $this->draft['quote'] = '';
            }
            if (!empty($this->draft['quote'])) {
                if ($this->draft['area'] !== '') {
                    $quote = $this->draft['quote'];
                    $this->printLine(ltrim(substr($quote, 0, 16000), "\n"));
                    if (strlen($quote) > 16000) {
                        $this->printLine('[Quote preview shortened for the terminal]');
                    }
                }
                $this->printLine('The quote will follow your reply. Enter /NOQUOTE to remove it.');
            }
            $this->printLine('Enter message text. /EX or Ctrl-Z sends; /ABORT cancels.');
        }
    }

    private function appendDraftLine(string $line): bool
    {
        $newLine = $line . "\r\n";
        if (preg_match('//u', $newLine) !== 1) {
            $this->printLine('Enter this line as UTF-8 text.');
        } elseif (strlen($this->draft['body']) + strlen($newLine) > 16000) {
            $this->printLine('Draft limit reached. Use /EX to send the saved lines, or /ABORT.');
        } else {
            $this->draft['body'] .= $newLine;
            return true;
        }
        return false;
    }

    private function composeInput(string $line): void
    {
        $control = strtoupper(trim($line));
        if ($control === '/ABORT') {
            $this->draft = null;
            $this->printLine('Draft discarded.');
            $this->prompt();
            return;
        }
        if (!empty($this->draft['fido']) && $this->draft['stage'] !== 'body') {
            $this->fidoDraftField($line);
            return;
        }
        if ($this->draft['stage'] === 'recipient') {
            $address = CM_FIDO_Packet_Terminal_Data::personalAddress($this->userId, $line, (int)($this->draft['packet_author'] ?? 0));
            if ($address === null) {
                $this->printLine('Enter a base callsign, optionally followed by @route.');
            } else {
                [$this->draft['recipient'], $this->draft['route']] = $address;
                $this->draft['stage'] = 'subject';
            }
            $this->composePrompt();
            return;
        }
        if ($this->draft['stage'] === 'subject') {
            $subject = sanitize_text_field($line);
            if ($subject === '' || strlen($subject) > 255 || preg_match('//u', $subject) !== 1) {
                $this->printLine('Enter a subject of up to 255 bytes.');
            } else {
                $this->draft['subject'] = $subject;
                $this->draft['stage'] = 'body';
            }
            $this->composePrompt();
            return;
        }
        if ($control === '/NOQUOTE' && isset($this->draft['quote'])) {
            $this->draft['quote'] = '';
            $this->printLine('Quoted bulletin removed.');
            return;
        }
        if ($control !== '/EX') {
            $this->appendDraftLine($line);
            return;
        }
        if (trim($this->draft['body']) === '') {
            $this->printLine('Enter a message before sending.');
            return;
        }

        $draft = $this->draft;
        $this->draft = null;
        try {
            if ($this->terminalCaller && !$this->refreshCallerAccess()) {
                return;
            }
            if (!empty($draft['caller_sysop'])) {
                $result = CM_FIDO_Terminal_Callers::submitMail($this->packetId, $draft['subject'], $draft['body']);
                $this->printLine($result);
                if ($result !== 'Local personal mail saved.') {
                    $this->draft = $draft;
                    $this->printLine('Use /EX to retry or /ABORT to discard the draft.');
                    return;
                }
                $this->prompt();
                return;
            }
            if (!empty($draft['fido'])) {
                if ($this->pendingCaller) {
                    $this->printLine('FidoNet mail is read-only while approval is pending.');
                    $this->prompt();
                    return;
                }
                $owner = $this->fidoOwner();
                if (!$owner) {
                    $result = new WP_Error('mailbox_unavailable', 'Mailbox unavailable. Reconnect and sign in again.');
                } elseif (!empty($draft['echo_area'])) {
                    $result = CM_FIDO_EchoMail::terminal_submit($owner, $draft);
                } else {
                    $result = CM_FIDO_Messages::queue_netmail($owner, $draft, false, $draft['reply']);
                }
            } else {
                $result = !empty($draft['nts'])
                    ? CM_FIDO_Packet_NTS::originate($this->userId, $draft['recipient'], $draft['subject'], $draft['body'])
                    : CM_FIDO_Packet_Terminal_Data::submit($this->userId, $draft, (int)($draft['packet_author'] ?? 0));
            }
        } catch (Throwable $error) {
            $this->printLine('Delivery status is unknown. Check the outbox before resending.');
            $this->prompt();
            return;
        }
        if (is_wp_error($result)) {
            $this->draft = $draft;
            $this->printLine($result->get_error_message() . ' Use /EX to retry or /ABORT to discard the draft.');
            return;
        }
        $this->printLine($result);
        $this->prompt();
    }

    private function fidoDraftField(string $line): void
    {
        $value = sanitize_text_field($line);
        switch ($this->draft['stage']) {
            case 'name':
                $owner = $this->fidoOwner();
                if (!$owner) {
                    $this->draft = null;
                    $this->printLine('Mailbox unavailable. Reconnect and sign in again.');
                    $this->prompt();
                    return;
                }
                if (strlen($value) > 128 || (!CM_FIDO_Messages::save_terminal_sender_name($owner['packet_id'], $value)
                    && CM_FIDO_Messages::terminal_sender_name($owner) === '')) {
                    $this->printLine('Enter a full name of up to 128 bytes.');
                } else {
                    $this->draft['stage'] = $this->draft['reply'] || !empty($this->draft['echo_area']) ? 'subject' : 'address';
                }
                break;
            case 'address':
                $address = CM_FIDO_FTN_Networks::canonical_aka($value, '');
                if ($address === null) {
                    $this->printLine('Enter a valid FTN address.');
                } else {
                    $this->draft['address'] = $address;
                    $this->draft['stage'] = 'recipient';
                }
                break;
            case 'recipient':
                if ($value === '' || strlen($value) > 36) {
                    $this->printLine('Enter a recipient name of up to 36 bytes.');
                } else {
                    $this->draft['recipient'] = $value;
                    $this->draft['stage'] = 'subject';
                }
                break;
            case 'subject':
                $value = $value !== '' ? $value : $this->draft['subject'];
                if ($value === '' || strlen($value) > 72) {
                    $this->printLine('Enter a subject of up to 72 bytes.');
                } else {
                    $this->draft['subject'] = $value;
                    $this->draft['stage'] = 'body';
                }
                break;
        }
        $this->composePrompt();
    }

    private function openJs8Console(string $argument): void
    {
        if ($this->packet || $this->bpqTerm || (!$this->userId && !$this->packetId)) {
            $this->printLine('Use JS8 CONSOLE from Telnet, SSH, or the web terminal.');
            return;
        }
        $ports = CM_FIDO_JS8_Received::receivePorts();
        $port = $argument === '' && count($ports) === 1 ? (int) array_key_first($ports)
            : (preg_match('/\A[1-9][0-9]{0,2}\z/D', $argument) ? (int) $argument : 0);
        if (!isset($ports[$port])) {
            $this->printLine($ports === [] ? 'No enabled JS8 ports.'
                : 'Use JS8 CONSOLE port. Available JS8 ports: ' . implode(', ', array_keys($ports)) . '.');
            return;
        }
        $this->suspendMonitorPane();
        $this->js8Console = ['port' => $port, 'local_time' => !empty($ports[$port]['js8_console_local_time']), 'mailbox_request' => null, 'mailbox_offer' => null, 'driver' => (string) ($ports[$port]['driver'] ?? ''), 'previous' => [$this->textMonitorPorts, $this->traceCursors, $this->monitorLines, $this->linkTrace]];
        $this->linkTrace = null;
        $this->js8Console['DEBUG'] = $this->js8Preference('cm_fido_js8_debug') === 'on';
        $this->js8Console['SHOWHB'] = $this->js8Preference('cm_fido_js8_showhb') !== 'off';
        $this->js8Console['pending'] = [];
        $this->textMonitorPorts = [$port];
        // Show the most recent events from the current worker snapshot on entry.
        $this->traceCursors = [$port => ['generation' => '', 'sequence' => 0]];
        $this->monitorLines = [];
        if (($ports[$port]['driver'] ?? '') === 'js8modem') { $this->printMonitorLine('JS8Modem: eligible station and subscribed-group queries use port controls; ACKs tentative.', $port); }
        if (($ports[$port]['driver'] ?? '') === 'js8net') {
            $this->printMonitorLine('JS8Net receive only: decoded monitor and passive history; RF commands unavailable.', $port);
        }
        if (!$this->packetProfile() || !$this->serviceEnabled('js8')) $this->printMonitorLine('JS8 receive only. Use EXIT to leave.',$port);
        $this->printMonitorLine('JS8 Console ' . $port . ' (' . ($this->js8Console['local_time'] ? 'local time: ' . wp_timezone_string() : 'UTC') . ') ' . $this->js8DisplayStatus() . ' | HELP | EXIT', $port);
    }

    private function closeJs8Console(): void
    {
        [$this->textMonitorPorts, $this->traceCursors, $this->monitorLines, $this->linkTrace] = $this->js8Console['previous'] + [3 => null];
        $this->js8Console = null;
        $this->menu = [];
        if ($this->ansiDisplay()) {
            $this->clearCallerDisplay();
        }
    }

    private function js8ReachabilityCommand(string $input, int $consolePort): bool
    {
        if (preg_match('/\AWHOHEARD(?: +(.*))?\z/iD', $input, $who)) {
            $lines = CM_FIDO_JS8_Reachability::whoLines(time(), $who[1] ?? '');
        } elseif (preg_match('/\AROUTE(?: +(.*))?\z/iD', $input, $route)) {
            $lines = CM_FIDO_JS8_Reachability::routeLines($route[1] ?? '', time(), $consolePort);
        } else {
            return false;
        }
        foreach ($lines as $line) {
            if ($consolePort > 0) {
                foreach (explode("\n", wordwrap($line, max(16, $this->columns - 2))) as $part) {
                    $this->printMonitorLine($part, $consolePort);
                }
            } else {
                $this->printLine($line);
            }
        }
        return true;
    }

    private function js8HeardLines(string $argument): array
    {
        $parts = preg_split('/\s+/', strtoupper(trim($argument)));
        $call = $parts[0] ?? '';
        $band = count($parts) <= 2 ? CM_FIDO_JS8_Received::bandArgument($parts[1] ?? '') : null;
        if ($band === null || !CM_FIDO_JS8_Received::hearingCall($call)) {
            return ['Use JS8 HEARD callsign [band], for example JS8 HEARD XX9XXX 20M.'];
        }
        $report = CM_FIDO_JS8_Received::hearingReports(time(), $band)[$call] ?? null;
        if ($report === null) {
            return ['No recent HEARING report from ' . $call . '.'];
        }
        $heading = sprintf('%s reported hearing at %s UTC (Port %d, to %s)%s', $call,
            gmdate('Y-m-d H:i:s', $report['time']), $report['port'], $report['to'],
            $report['dial'] === null ? '' : sprintf(' %.3f MHz', $report['dial'] / 1000000));
        if (!empty($report['partial'])) { $heading .= ' [partial, unverified]'; }
        return explode("\n", wordwrap($heading . "\n" . implode(' ', $report['heard']), max(16, $this->columns - 2)));
    }

    private function requestJs8Heartbeat(int $port): string
    {
        if (!$this->serviceEnabled('js8') || !CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
            return 'Sysop access required to send a JS8 heartbeat.';
        }
        $ports = CM_FIDO_JS8_Queries::ports();
        if ($port === 0 && count($ports) === 1) {
            $port = (int) array_key_first($ports);
        }
        if (!isset($ports[$port])) {
            return 'Select a connected, transmit-enabled JS8Call port with JS8 HB <port>.';
        }
        return CM_FIDO_RF_Beacon::request($port, 'heartbeat') ?? 'JS8 heartbeat request queued. Watch MON for transmit activity.';
    }

    /** Only a remote destination may fall through to the RF request queue. */
    private function localJs8Reply(int $port, string $destination, string $command): ?string
    {
        $station = CM_FIDO_JS8_Queries::station();
        if ($station === '' || strtoupper(trim($destination)) !== $station) {
            return null;
        }
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
            return 'Sysop access required for local JS8 replies.';
        }
        $call = CM_FIDO_JS8_Queries::operator($this->userId, $this->packetId);
        $card = CM_FIDO_JS8_Received::ports()[$port] ?? null;
        if ($call === '' || !$card) {
            return 'Local replies require a verified callsign and an enabled JS8 port.';
        }
        require_once __DIR__ . '/class-cm-fido-js8-port.php';
        require_once dirname(__DIR__) . '/includes/class-cm-fido-js8-bulletins.php';
        $input = strtoupper(trim($command));
        $now = time();
        $prefix = '[LOCAL ' . $station . '] ';
        $job = ['call' => $call, 'command' => $input];
        $state = [];
        $bulletin = CM_FIDO_JS8_Bulletins::query($input === 'BULLS?' ? 'BULL?' : $input);
        if ($bulletin !== null) {
            $job['command'] = 'BULL';
            $job['bulletin'] = $bulletin;
        } elseif (preg_match('/\AQUERY MSG(?:S\??| ([1-9][0-9]{0,18}))\z/D', $input, $mail)) {
            if (empty($card['js8_mail']) || (isset($mail[1]) && (string) (int) $mail[1] !== $mail[1])) {
                return $prefix . 'Mail pickup disabled or message ID invalid.';
            }
            return $prefix . CM_FIDO_JS8_Mail::query(['from' => $call, 'kind' => isset($mail[1]) ? 'get' : 'list',
                'id' => (int) ($mail[1] ?? 0)], $now);
        } elseif ($input === 'WX?') {
            if (empty($card['js8_weather_reply'])) {
                return $prefix . 'Weather replies disabled.';
            }
            require_once __DIR__ . '/class-cm-fido-aprs-weather.php';
            $card['weather_settings'] = (array) get_option(CM_FIDO_APRS::OPTION_NAME, []);
        } elseif (preg_match('/\APOST\?(?: +(\S+))?\z/D', $input, $post)) {
            $job['command'] = 'BLOG';
            $job['author'] = $post[1] ?? $station;
            if (!CM_FIDO_JS8_Received::hearingCall($job['author']) || !CM_FIDO_JS8_Microblog::enabled()
                || empty($card['js8_microblog_receive']) || empty($card['js8_microblog_direct_reply'])
                || ($job['author'] !== $station && empty($card['js8_microblog_share_other']))) {
                return $prefix . 'No permitted microblog reply.';
            }
        } elseif (in_array($input, ['SNR?', 'HB', 'HEARTBEAT'], true)) {
            return $prefix . 'No received RF signal to measure SNR.';
        } elseif (preg_match('/\AMSG(?: |$)/D', $input)) {
            return $prefix . 'No message stored. Use MSG TO:CALLSIGN MESSAGE without a station prefix for pickup.';
        } elseif ($input !== 'AGN?') {
            $query = CM_FIDO_JS8_Queries::command($input);
            if ($query === null) {
                return $prefix . 'No automatic reply for this command.';
            }
            $status = CM_FIDO_KISS_Port_Settings::liveStatus()[$port] ?? [];
            if (CM_FIDO_JS8_Radio_Control::matches($card, $status) && ($status['connection_state'] ?? '') === 'connected'
                && ($status['local_query']['station'] ?? '') === $station) {
                $state = $status['local_query'];
            }
            if ($query === 'HEARING?' || str_starts_with($query, 'QUERY CALL ')) {
                if (!$state || empty($status['dial']) || ($status['dial_time'] ?? 0) < $now - 45) {
                    return $prefix . 'Current band or worker observations unavailable.';
                }
                $job['band'] = CM_FIDO_JS8_Received::band((int) $status['dial']);
                $job['command'] = $query === 'HEARING?' ? $query : 'QUERY CALL';
                $job['text'] = substr($query, 11);
            }
        }
        $value = CM_FIDO_JS8_Port::formatQuery($job, $now, $card, $station, $state['heard'] ?? [],
            $state['checks'] ?? [], $this->js8Console['local_repeat'] ?? null);
        if ($value !== '' && !in_array($job['command'], ['WX?', 'BULL', 'AGN?', 'BLOG'], true)) {
            $this->js8Console['local_repeat'] = ['call' => $call, 'value' => $value, 'expires' => $now + 300];
        }
        return $prefix . ($value === '' ? 'No reply available.' : $value);
    }

    private function queueJs8ConsoleTransmission(int $port, string $destination, string $command, bool $allowGroup = true): void
    {
        $local = $this->localJs8Reply($port, $destination, $command);
        if ($local !== null) {
            foreach (explode("\n", wordwrap($local, max(16, $this->columns - 2), "\n", true)) as $part) {
                $this->printMonitorLine($part, $port);
            }
            return;
        }
        $id = null;
        $relayNumber = null;
        $error = CM_FIDO_JS8_Queries::request($this->userId, $this->packetId, $port, $destination, $command, true, $id, $allowGroup, 0, $relayNumber, true);
        if ($error === null && $relayNumber !== null) {
            $this->js8Console['watch'][$relayNumber] = [];
            $this->printMonitorLine('JS8 request #' . $relayNumber . ' queued. TRACK ' . $relayNumber . ' for status.', $port);
        } else {
            $this->printMonitorLine($error ?? 'JS8 transmission queued for ' . strtoupper($destination) . '.', $port);
        }
        $destination = strtoupper($destination);
        if ($error !== null || str_starts_with($destination, '@')) {
            return; // Group replies are live activity, not a single-station mailbox offer.
        }
        $command = strtoupper(trim($command));
        if (in_array($command, ['QUERY MSGS', 'QUERY MSGS?'], true)) {
            $this->js8Console['mailbox_offer'] = null;
            $this->js8Console['mailbox_request'] = ['id' => $id, 'station' => $destination, 'message' => ''];
        } elseif (preg_match('/\AQUERY MSG +([1-9][0-9]{0,18})\z/D', $command, $match)) {
            $this->js8Console['mailbox_request'] = ['id' => $id, 'station' => $destination, 'message' => $match[1]];
        }
    }

    private function showJs8MailboxOffer(int $port): void
    {
        $offer = $this->js8Console['mailbox_offer'];
        if ($offer === null) {
            $this->printMonitorLine('No offered message ID. Enter MAILBOX CALLSIGN to query a station.', $port);
            return;
        }
        $this->printMonitorLine($offer['station'] . ' offers MSG ID ' . $offer['id']
            . ($offer['more'] === '0' ? '' : ' (+' . $offer['more'] . ' more)') . '. Enter GET ' . $offer['id'] . '.', $port);
    }

    private function receiveJs8MailboxReply(array $reply, int $port): void
    {
        $request = $this->js8Console['mailbox_request'];
        if ($request === null || $request['id'] === null || ($reply['request'] ?? '') !== $request['id']
            || ($reply['station'] ?? '') !== $request['station']) {
            return;
        }
        $this->js8Console['mailbox_request'] = null;
        $this->js8Console['mailbox_offer'] = isset($reply['id']) ? $reply : null;
        if ($reply['kind'] === 'no') {
            $this->printMonitorLine($reply['station'] . ($request['message'] === '' ? ' reports no stored messages.'
                : ' did not offer message ID ' . $request['message'] . '.'), $port);
            return;
        }
        if ($reply['kind'] === 'message') {
            $this->printMonitorLine('Mailbox reply from ' . $reply['station'] . ' after requesting ID ' . $request['message'] . ':', $port);
            foreach (explode("\n", wordwrap($reply['text'], max(16, $this->columns - 2), "\n", true)) as $line) {
                $this->printMonitorLine($line, $port);
            }
            $this->printMonitorLine(match ($reply['saved'] ?? '') {
                'read' => 'Saved in Personal Mail and marked read.',
                'unread' => 'Saved in Personal Mail. Could not mark it read.',
                default => 'Personal Mail save was not confirmed.',
            }, $port);
        }
        if ($this->js8Console['mailbox_offer'] !== null) {
            $this->showJs8MailboxOffer($port);
        }
    }

    private function blogCommand(string $argument, int $port): array
    {
        require_once dirname(__DIR__) . '/includes/class-cm-fido-js8-microblog.php';
        $argument = trim($argument);
        [$verb, $value] = array_pad(preg_split('/ +/', $argument, 2), 2, '');
        $verb = strtoupper($verb);
        $reader = CM_FIDO_Packet_Bulletins::reader_id($this->userId, $this->packetId);
        if ($verb === 'HELP') {
            $help = ['BLOG | BLOG NEW | BLOG BY CALLSIGN | BLOG READ ID - Local MICROBLOG bulletins.',
                'BLOG POST MESSAGE - Publish (120 ASCII characters; uppercase).',
                'BLOG QUERY [CALLSIGN] - Send POST? to the configured group or station.',
                'BLOG QUERY TARGET AUTHOR - Request the named author from TARGET (group or station).'];
            if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                $help[] = 'BLOG REPOST ID - Repeat an approved original RF group post once.';
                $help[] = 'Reposts obey port author, age, spacing, hourly and daily limits.';
                $help[] = 'BLOG STATUS | QUEUE | ANNOUNCE ID | HOLD | RESUME (sysop; selected port)';
            }
            return $help;
        }
        if ($verb === 'POST') {
            return [CM_FIDO_JS8_Microblog::publish($this->userId, $this->packetId, $port, $value)];
        }
        if (in_array($verb, ['STATUS','QUEUE','ANNOUNCE','REPOST','HOLD','RESUME'], true)) {
            if (!CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                return ['Sysop access required.'];
            }
            if ($port <= 0) {
                return ['Open JS8 Console on the desired port.'];
            }
            $card = CM_FIDO_JS8_Received::ports()[$port] ?? [];
            return match ($verb) {
                'STATUS' => ['Microblog port ' . $port . ': group ' . ($card['js8_microblog_group'] ?? '@BLOG')
                    . '; storage ' . (CM_FIDO_JS8_Microblog::enabled() ? 'on' : 'off')
                    . '; receive ' . (!empty($card['js8_microblog_receive']) ? 'on' : 'off')
                    . '; announce ' . (!empty($card['js8_microblog_announce']) ? 'on' : 'off')
                    . '; directed replies ' . (!empty($card['js8_microblog_direct_reply']) ? 'on' : 'off')
                    . '; group replies ' . (!empty($card['js8_microblog_group_reply']) ? 'on' : 'off')
                    . '; named-author sharing ' . (!empty($card['js8_microblog_share_other']) ? 'on' : 'off')
                    . '; repost ' . ($card['js8_repost']['mode'] ?? 'off')
                    . '; age h ' . ($card['js8_repost']['age'] ?? 24)
                    . '; spacing min ' . ($card['js8_repost']['interval'] ?? 30)
                    . '; hourly/daily ' . ($card['js8_repost']['hourly'] ?? 2) . '/' . ($card['js8_repost']['daily'] ?? 6)
                    . '; hold ' . (CM_FIDO_JS8_Microblog::held($port) ? 'on' : 'off')],
                'QUEUE' => [CM_FIDO_JS8_Queries::blogQueue($port)],
                'HOLD', 'RESUME' => [CM_FIDO_JS8_Microblog::hold($this->userId, $port, $verb === 'HOLD')
                    ? 'Microblog RF hold ' . ($verb === 'HOLD' ? 'enabled' : 'cleared') . '. Does not recall transmissions already submitted to modem.'
                    : 'Microblog hold could not be saved.'],
                'ANNOUNCE' => [ctype_digit($value) && (int)$value > 0
                    ? CM_FIDO_JS8_Microblog::announce($this->userId, $this->packetId, $port, (int)$value)
                    : 'Use BLOG ANNOUNCE ID.'],
                'REPOST' => [ctype_digit($value) && (int)$value > 0
                    ? CM_FIDO_JS8_Repost::manual($this->userId, $this->packetId, $port, (int)$value)
                    : 'Use BLOG REPOST ID.'],
            };
        }
        if ($verb === 'QUERY') {
            if ($port <= 0) {
                return ['Open JS8 Console on the desired port.'];
            }
            $card = CM_FIDO_JS8_Received::ports()[$port] ?? [];
            $parts = $value === '' ? [] : preg_split('/ +/', strtoupper($value));
            $group = $card['js8_microblog_group'] ?? '@BLOG';
            $destination = $parts[0] ?? $group;
            $author = $parts[1] ?? '';
            if (count($parts) > 2 || ($author !== '' && !preg_match('~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', $author))) {
                return ['Use BLOG QUERY [TARGET [AUTHOR]].'];
            }
            if (str_starts_with($destination, '@') && $destination !== $group) {
                return ['Use the configured microblog group or a station callsign.'];
            }
            $local = $this->localJs8Reply($port, $destination, 'POST?' . ($author !== '' ? ' ' . $author : ''));
            if ($local !== null) {
                return [$local];
            }
            $id = null;
            return [CM_FIDO_JS8_Queries::request($this->userId, $this->packetId, $port, $destination,
                'POST?' . ($author !== '' ? ' ' . $author : ''), true, $id, true) ?? 'Microblog query queued for ' . $destination . '.'];
        }
        if (!in_array($verb, ['', 'NEW', 'BY', 'READ'], true) || ($verb === 'READ' && (!ctype_digit($value) || (int)$value <= 0))
            || ($verb === 'BY' && !preg_match('~\A(?=[A-Z0-9/]*[0-9])[A-Z0-9]{3,8}(?:/[A-Z0-9]{1,8}){0,2}\z~D', strtoupper($value)))) {
            return ['Use BLOG HELP.'];
        }
        $rows = CM_FIDO_JS8_Microblog::rows($reader, $verb === 'BY' ? strtoupper($value) : '', $verb === 'NEW', $verb === 'READ' ? (int)$value : 0);
        if (!$rows) {
            return ['No matching microblog posts.'];
        }
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = '#' . $row->message_number . ' ' . $row->from_field . ' ' . $row->message_date_utc . ' UTC'
                . ($row->source_map_peer === '@LOCALBLOG' ? ' [local]' : ' [RF claim via ' . $row->source_bbs . ']')
                . ($verb !== 'READ' && $row->unread ? ' [new]' : '');
            $lines[] = $verb === 'READ' ? $row->body : substr($row->body, 0, 60);
            if ($verb === 'READ') {
                CM_FIDO_Packet_Bulletins::mark_offline_read($reader, (int)$row->area_id, [(int)$row->id]);
            }
        }
        return $lines;
    }

    private function js8DisplayStatus(): string
    {
        return 'DEBUG ' . ($this->js8Console['DEBUG'] ? 'ON' : 'OFF')
            . ' | SHOWHB ' . ($this->js8Console['SHOWHB'] ? 'ON' : 'OFF');
    }

    private function js8Preference(string $key): string
    {
        return (string)($this->userId ? get_user_meta($this->userId, $key, true)
            : get_option($key.'_packet_'.$this->packetId, ''));
    }

    private function js8DisplayCommand(string $name, string $value): string
    {
        if ($value === '') {
            return $name . ($this->js8Console[$name] ? ' ON' : ' OFF');
        }
        if (!in_array($value, ['ON', 'OFF'], true)) {
            return 'Use ' . $name . ' [ON|OFF].';
        }
        $key = 'cm_fido_js8_' . strtolower($name);
        $saved = strtolower($value);
        // WordPress also returns false when the stored value is unchanged.
        if ($this->userId) update_user_meta($this->userId, $key, $saved);
        else update_option($key.'_packet_'.$this->packetId, $saved, false);
        if ($this->js8Preference($key) !== $saved) {
            return 'Could not save ' . $name . '. Display unchanged.';
        }
        $this->js8Console[$name] = $value === 'ON';
        return $name . ' ' . $value . ' - preference saved.';
    }

    private function dispatchJs8Console(string $line): void
    {
        $port = $this->js8Console['port'];
        if ((!$this->packetProfile() || !$this->serviceEnabled('js8')) &&
            !preg_match('/^(?:BLOG(?: (?:READ|HELP|NEW|BY)\b.*)?$|HELP|EXIT|CLEAR|RESET|DEBUG|SHOWHB|WHOHEARD|ROUTE|HEARD|HEARDGROUPS?|RX|OUTBOX|TRACK|CANCEL|STATUS|[?])(?: |$)/iD',$line)) {
            $this->printMonitorLine('JS8 receive only. Transmission requires permission and a verified callsign.',$port);
            $this->prompt();
            return;
        }
        if (in_array(strtoupper($line), ['CLEAR', 'RESET'], true)) {
            // Preserve the worker cursor, pending frames and the caller's previous MON pane.
            $this->monitorLines = [];
            if (!$this->ansiDisplay()) {
                if ($this->displayTransport === '' || strtoupper((string) $this->terminalType) === 'DUMB') {
                    $this->printLine(str_repeat("\n", $this->rows - 1), false);
                } else {
                    $this->clearCallerDisplay();
                }
            }
            $this->prompt();
            return;
        }
        if (preg_match('/\ASEND(?: +|\z)/iD', $line) && !preg_match('/\ASEND +VIA(?: +|\z)/iD', $line)) {
            $number = null;
            $result = preg_match('/\ASEND +([^ >]+) +(.+)\z/iD', $line, $m)
                ? CM_FIDO_JS8_Queries::send($this->userId, $this->packetId, $port, $m[1], $m[2], number: $number)
                : 'SEND DESTCALL TEXT | SEND DESTCALL MSG TEXT | SEND VIA RELAYCALL DESTCALL TEXT';
            if ($number !== null) {
                $this->js8Console['watch'][$number] = [];
            }
            $this->printMonitorLine($result, $port);
            $this->prompt();
            return;
        }
        if (preg_match('/\A(?:RELAY|SEND +VIA|OUTBOX|TRACK|CANCEL)(?: +|\z)/iD', $line)) {
            if (preg_match('/\A(?:RELAY|SEND +VIA) +([^ >]+) +([^ >]+) +([^ >].*)\z/iD', $line, $m)) {
                $this->queueJs8ConsoleTransmission($port, $m[1], '>' . $m[2] . '>' . $m[3], false);
            } elseif (preg_match('/\A(OUTBOX|(?:TRACK|CANCEL) +[1-9][0-9]*)\z/iD', $line)) {
                $args = preg_split('/ +/', strtoupper($line));
                $result = CM_FIDO_JS8_Relay_Outbox::console($this->userId, $this->packetId, $port, $args[0], $args[1] ?? '', time());
                if ($args[0] === 'CANCEL' && $result === '#' . $args[1] . ' CANCELLED') {
                    unset($this->js8Console['watch'][$args[1]]);
                }
                foreach (explode("\n", $result) as $entry) {
                    $this->printMonitorLine($entry, $port);
                }
            } else {
                $this->printMonitorLine('RELAY or SEND VIA followed by relay, destination and text | OUTBOX | TRACK ID | CANCEL ID', $port);
            }
            $this->prompt();
            return;
        }
        if (preg_match('/\A(DEBUG|SHOWHB)(?:\s+(.*))?\z/D', strtoupper($line), $display)) {
            $this->printMonitorLine($this->js8DisplayCommand($display[1], $display[2] ?? ''), $port);
            $this->prompt();
            return;
        }
        require_once dirname(__DIR__) . '/includes/class-cm-fido-js8-radio-control.php';
        require_once dirname(__DIR__) . '/includes/class-cm-fido-js8-mail.php';
        $deposit = CM_FIDO_JS8_Mail::consoleDeposit($line, $this->userId, $this->packetId, $port);
        if ($deposit !== null) {
            $this->printMonitorLine($deposit, $port);
            $this->prompt();
            return;
        }
        if (($card = CM_FIDO_JS8_Received::receivePorts()[$port] ?? []) && ($card['driver'] ?? '') === 'js8net'
            && preg_match('/\A(?:RX (?:STATUS|BUFFERS)|RIG STATUS)\z/iD', trim($line))) {
            $status = CM_FIDO_KISS_Port_Status::current($card, CM_FIDO_KISS_Port_Settings::liveStatus());
            if (!CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                $this->printMonitorLine('Sysop access required.', $port);
            } else {
                $this->printMonitorLine('JS8Net receive only | Rig ' . (!empty($status['rig_online']) ? 'online' : 'offline/unknown')
                    . ' | Dial ' . ($status['dial'] ?? 'unknown') . ' | PTT ' . (isset($status['ptt']) ? ($status['ptt'] ? 'ON' : 'OFF') : 'unknown')
                    . ' | RX ' . ($status['rx_protection'] ?? 'unknown') . ' | incomplete buffers ' . ($status['rx_buffers'] ?? 0), $port);
            }
            $this->prompt();
            return;
        }
        if (preg_match('/\A(?:TXQUEUE(?:\s|\z)|RX +(?:STATUS|BUFFERS)(?:\s|\z))/iD', $line)) {
            $lines = CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)
                ? CM_FIDO_JS8_Tx_Queue::console($this->userId, $port, strtoupper(preg_replace('/ +/', ' ', trim($line))))
                : ['Sysop access required.'];
            foreach ($lines as $entry) {
                foreach (explode("\n", wordwrap($entry, max(16, $this->columns - 2), "\n", true)) as $part) {
                    $this->printMonitorLine($part, $port);
                }
            }
            $this->prompt();
            return;
        }
        if (preg_match('/\AGROUPMAIL(?: +(.+))?\z/iD', $line, $groups)) {
            $this->printMonitorLine(CM_FIDO_JS8_Group_Mail::preference($this->userId, $groups[1] ?? ''), $port);
            $this->prompt();
            return;
        }
        if (preg_match('/\ABLOG(?: +|\z)/iD', $line)) {
            foreach ($this->blogCommand(trim(substr($line, 4)), $port) as $entry) {
                foreach (explode("\n", wordwrap($entry, max(16, $this->columns - 2), "\n", true)) as $part) {
                    $this->printMonitorLine($part, $port);
                }
            }
            $this->prompt();
            return;
        }
        if (preg_match('/\AHEARDGROUPS?(?: +|\z)/iD', $line)) {
            foreach (CM_FIDO_JS8_Groups::consoleLines($line, time(), !empty($this->js8Console['local_time'])) as $entry) {
                foreach (explode("\n", wordwrap($entry, max(16, $this->columns - 2))) as $part) {
                    $this->printMonitorLine($part, $port);
                }
            }
            $this->prompt();
            return;
        }
        if (CM_FIDO_JS8_Radio_Control::recognizes($line)) {
            $message = CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)
                ? (CM_FIDO_JS8_Radio_Control::request($this->userId, $port, $line) ?? 'Radio control queued; watch for the modem result.')
                : 'Sysop access required.';
            $this->printMonitorLine($message, $port);
            $this->prompt();
            return;
        }
        switch (strtoupper($line)) {
            case 'EXIT':
                $this->closeJs8Console();
                break;
            case 'MAILBOX':
                $this->showJs8MailboxOffer($port);
                break;
            case 'HB':
                $this->printMonitorLine($this->requestJs8Heartbeat($port), $port);
                break;
            case 'HELP':
            case '?':
                if ((CM_FIDO_JS8_Received::receivePorts()[$port]['driver'] ?? '') === 'js8net') {
                    $this->printMonitorLine('JS8Net: decoded frames and locally assembled observations, not verified mailbox messages.', $port);
                    $this->printMonitorLine('CLEAR/RESET | DEBUG [ON|OFF] | SHOWHB [ON|OFF] | HEARDGROUPS [BAND] | HEARDGROUP @GROUP [BAND] | EXIT', $port);
                    $this->printMonitorLine('Sysops: RIG STATUS | RX STATUS | RX BUFFERS. No RF transmit or modem control.', $port);
                    $this->printMonitorLine('Mail, automatic replies and microblog storage need verified directed envelopes and later TX support.', $port);
                    break;
                }
                if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $this->printMonitorLine('Local station queries (no RF): ' . CM_FIDO_JS8_Queries::station() . ' BULLS? | INFO? | QUERY MSGS', $port);
                    $this->printMonitorLine('Check BBS AUTO, @ALLCALL and per-requester cooldown on this port. EXIT then HELP js8-status for details.', $port);
                    $this->printMonitorLine('HB | HB STATUS | RIG STATUS | VERSION | FREE (sysop)', $port);
                    $this->printMonitorLine('TXQUEUE [ID] | TXQUEUE CANCEL ID - Pending work on this port (sysop).', $port);
                    $this->printMonitorLine('TXQUEUE HOLD | TXQUEUE RESUME - Pause new BBS TX. Expiry continues.', $port);
                    $this->printMonitorLine('RX STATUS | RX BUFFERS - Protection and recent partial frames without text.', $port);
                    $this->printMonitorLine('RIG STATUS and HB STATUS show hold reasons; eligible JS8Modem interruption holds may recover after the configured delay.', $port);
                    if ((CM_FIDO_JS8_Received::receivePorts()[$port]['driver'] ?? '') === 'js8modem') {
                        $this->printMonitorLine('RIG STATUS uses RIG.GET_HEALTH when supported. Check sample age and failure streak before relying on PTT.', $port);
                        $this->printMonitorLine('FREQ [Hz] | BAND [40m] | OFFSET [500-2500 Hz] | SPEED [NORMAL/FAST/SLOW]', $port);
                        $this->printMonitorLine('JS8Modem SPEED selects BBS TX only; all A/B/E RX modes remain enabled. SPEED or RIG STATUS shows both.', $port);
                        $this->printMonitorLine('TX speed defaults to Normal on worker start and survives modem reconnects.', $port);
                        $this->printMonitorLine('HB offset: 500-950 Hz, recent decodes; 500 Hz fallback if occupied.', $port);
                        $this->printMonitorLine('Decoded normal heartbeat frames can receive enabled BBS replies; CQ cannot.', $port);
                        $this->printMonitorLine('Enabled query replies cover SNR?, INFO?, GRID?, STATUS? and HEARING? to subscribed groups.', $port);
                        $this->printMonitorLine('Custom groups require modem support; checksum-less requests do not authenticate the sender.', $port);
                    } else {
                        $this->printMonitorLine('FREQ [Hz] | BAND [40m] | OFFSET [500-2500 Hz] | SPEED [NORMAL/FAST/JS8 40/SLOW/JS8 60]', $port);
                    }
                    $this->printMonitorLine('FILTER [ON/OFF or center width] | GROUPS [ADD @GROUP or @GROUP ... or CLEAR]', $port);
                    $this->printMonitorLine('JS8Modem: GROUPS REMOVE @GROUP; port card lists saved and heard groups with row controls.', $port);
                    $this->printMonitorLine('HALT | TUNE ON/OFF | RIG RESUME (HALT/TUNE hold BBS TX until resumed).', $port);
                    $this->printMonitorLine('TUNE automatically stops after the configured 5-30 seconds.', $port);
                }
                if ((CM_FIDO_JS8_Received::receivePorts()[$port]['driver'] ?? '') === 'js8modem') {
                    $this->printMonitorLine('JS8Modem RX is unverified; DEBUG ON shows frames and incomplete reasons.', $port);
                    $this->printMonitorLine('RX shows available frequency and offset; freq~ uses the recent dial poll.', $port);
                }
                $this->printMonitorLine('Busy or cooldown heartbeat requests retry for up to five minutes; no duplicate catch-up sends.', $port);
                $this->printMonitorLine('Heartbeat API responses and possible TX stages are not RF confirmation.', $port);
                $this->printMonitorLine('RX protection defers unrelated TX for six slots by default. See RIG STATUS.', $port);
                $this->printMonitorLine('Heartbeat replies, including MSG ID offers, leave the RX timer unchanged.', $port);
                $this->printMonitorLine('BLOG HELP - Read, publish and query MICROBLOG posts; RF announcements/replies are opt-in.', $port);
                $this->printMonitorLine('Web and Console share TRACK IDs and blacklists. See JS8 Outbox on the map.', $port);
                $this->printMonitorLine('Cross-call TX: enabled port, approved login and verified call unless blocked.', $port);
                $this->printMonitorLine('Text/MSG adds FROM yourcall AT station. Queries use the RF station.', $port);
                $this->printMonitorLine('Ask for replies as STATION MSG TO:YOURCALL TEXT. Use Personal Mail.', $port);
                $this->printMonitorLine('No cross-call GET, group TX, heartbeat or radio controls.', $port);
                $this->printMonitorLine('CALLSIGN SNR? | INFO? | GRID? | STATUS? | HEARING? | WX?', $port);
                $this->printMonitorLine('CALLSIGN QUERY CALL OTHERCALL? | HEARD CALLSIGN [BAND] | EXIT', $port);
                $this->printMonitorLine('HEARD marks partial JS8Modem reports; only complete calls are retained.', $port);
                $this->printMonitorLine('JS8Modem: enabled auto pickup handles eligible heartbeat mail offers.', $port);
                $this->printMonitorLine('MSG TO:CALLSIGN MESSAGE - Local JS8 pickup only, no TX or Packet.', $port);
                $this->printMonitorLine('Space after colon optional. Use up to 160 JS8 characters.', $port);
                $this->printMonitorLine('CALLSIGN MSG MESSAGE | CALLSIGN MSG TO:RECIPIENT MESSAGE', $port);
                $this->printMonitorLine('MAILBOX CALLSIGN - Query stored messages. MAILBOX shows the current offer.', $port);
                $this->printMonitorLine('GET ID - Retrieve the offered message and save it in Personal Mail.', $port);
                $this->printMonitorLine('CALLSIGN QUERY MSGS | CALLSIGN QUERY MSG ID', $port);
                $this->printMonitorLine('CALLSIGN BULL? | BULL AREAS? | BULL AREA? | BULL ID?', $port);
                $this->printMonitorLine('CALLSIGN BULL [AREA] BEFORE ID?', $port);
                $this->printMonitorLine('CALLSIGN MESSAGE | RELAYCALL>MESSAGE | RELAYCALL>DESTCALL>MESSAGE', $port);
                $this->printMonitorLine('Relay defaults off. Enabled traffic allows all stations except blocked calls.', $port);
                $this->printMonitorLine('SEND DESTCALL [MSG] TEXT - opt-in routing, direct then eligible relays.', $port);
                $this->printMonitorLine('SEND MSG deposits can wait for a path. No retries after submission.', $port);
                $this->printMonitorLine('RELAY RELAYCALL DESTCALL TEXT | SEND VIA RELAYCALL DESTCALL MSG TEXT', $port);
                $this->printMonitorLine('OUTBOX (last 10) | TRACK ID | CANCEL ID before submission starts', $port);
                $this->printMonitorLine('Your numbered sends show submission, TX start and duration even with DEBUG OFF.', $port);
                $this->printMonitorLine('TRACK ID shows UTC history. TX COMPLETED is local, delivery may be unconfirmed.', $port);
                $this->printMonitorLine('Completed individual MSG: Personal Mail sent, via JS8; delivery unconfirmed.', $port);
                $this->printMonitorLine('Direct ACK matches are tentative. A relay ACK covers only the first hop.', $port);
                $this->printMonitorLine('Forwarding and return ACKs are opt-in. ACK does not prove storage.', $port);
                $this->printMonitorLine('@MYGROUP MESSAGE | @MYGROUP SNR? | @MYGROUP MSG MESSAGE', $port);
                $this->printMonitorLine('Group names: up to 8 letters/digits after @; e.g. @GROUP/1, @ALLCALL.', $port);
                $this->printMonitorLine('Group MSG may store a copy at multiple stations; replies are not mailbox offers.', $port);
                $this->printMonitorLine('Use individual callsigns for MAILBOX/GET. Heartbeats remain sysop-only.', $port);
                $this->printMonitorLine('CALLSIGN SNR REPORT | INFO TEXT | GRID LOCATOR', $port);
                $this->printMonitorLine('CALLSIGN AGN? | QSL? | QSL | YES | NO | HW CPY?', $port);
                $this->printMonitorLine('CALLSIGN RR | FB | 73 | SK | DIT DIT', $port);
                $this->printMonitorLine('WHOHEARD [BAND] | ROUTE CALLSIGN [BAND] - Ranked paths, no TX.', $port);
                $this->printMonitorLine('GROUPMAIL [@GROUP ON|OFF] - Local Personal Mail only. No modem change.', $port);
                $this->printMonitorLine('HEARDGROUPS [BAND] | HEARDGROUP @GROUP [BAND] - Passive group discovery.', $port);
                $this->printMonitorLine('WHOHEARD 20M filters local HEARING and PSK reports; no band shows all.', $port);
                $this->printMonitorLine('Optional RF archives are private in WordPress Radio Activity Log; this console is live activity.', $port);
                if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
                    $this->printMonitorLine('Packet Ports: Conservative (AUTO off), BBS managed or JS8Call managed.', $port);
                    $this->printMonitorLine('Sysop: blacklist a user ID or call for cross-call TX, a call for relay.', $port);
                    $this->printMonitorLine('The API cannot verify the separate native JS8Call allowlist.', $port);
                    $this->printMonitorLine('BBS managed: confirm local-only allowlist, HB timer and HB ACK off.', $port);
                    $this->printMonitorLine('Confirmation saves separately. RIG STATUS shows ownership.', $port);
                }
                $this->printMonitorLine('DEBUG [ON|OFF] - Frames, modem reasons, PTT, API, retries and RX timer. Default OFF.', $port);
                $this->printMonitorLine('CLEAR | RESET - Clear this screen. Keep monitoring and settings.', $port);
                $this->printMonitorLine('SHOWHB [ON|OFF] - Routine received heartbeats. Default ON. Offers stay visible.', $port);
                $this->printMonitorLine('Omit ON/OFF to check. Both settings follow your account across ports.', $port);
                $this->printMonitorLine('For your RF pickup preference, EXIT and use JS8 PICKUP at the Node.', $port);
                break;
            case '':
                break;
            default:
                if ($this->js8ReachabilityCommand($line, $port)) {
                    break;
                }
                if (preg_match('/\AMAILBOX +(\S+)\z/iD', $line, $mailbox)) {
                    if (str_starts_with($mailbox[1], '@')) {
                        $this->printMonitorLine('MAILBOX requires an individual station callsign.', $port);
                    } else {
                        $this->queueJs8ConsoleTransmission($port, $mailbox[1], 'QUERY MSGS', false);
                    }
                } elseif (preg_match('/\AGET +([1-9][0-9]{0,18})\z/iD', $line, $get)) {
                    $offer = $this->js8Console['mailbox_offer'];
                    if (($offer['id'] ?? '') === $get[1]) {
                        $this->queueJs8ConsoleTransmission($port, $offer['station'], 'QUERY MSG ' . $get[1], false);
                    } else {
                        $this->showJs8MailboxOffer($port);
                    }
                } elseif (preg_match('/\AHEARD(?: +(.*))?\z/iD', $line, $heard)) {
                    foreach ($this->js8HeardLines($heard[1] ?? '') as $entry) {
                        $this->printMonitorLine($entry, $port);
                    }
                } elseif (preg_match('/\A([^\s>]+)(?: +|(?=>))(.+)\z/D', $line, $directed)) {
                    $this->queueJs8ConsoleTransmission($port, $directed[1], $directed[2]);
                } else {
                    $this->printMonitorLine('Enter a callsign or @group and query or message, or HELP.', $port);
                }
        }
        $this->prompt();
    }

    private function drawJs8Console(): void
    {
        $port = $this->js8Console['port'];
        $screen = "\x1b[r\x1b[2J\x1b[H" . $this->encodeDisplay(
            $this->displayLabel('JS8 ' . $port . ' (' . (!empty($this->js8Console['local_time']) ? 'local time' : 'UTC') . ') | ' . $this->js8DisplayStatus() . ' | HELP | EXIT'));
        foreach (array_values(array_slice($this->monitorLines, -($this->rows - 2))) as $index => [$text]) {
            $screen .= sprintf("\x1b[%d;1H", $index + 2)
                . $this->encodeDisplay($this->displayLabel(self::cleanOutput($text)));
        }
        $prompt = 'JS8 ' . $port . '> ';
        $screen .= sprintf("\x1b[%d;1H", $this->rows) . $prompt;
        $screen .= $this->encodeDisplay(substr($this->line, -max(1, $this->columns - strlen($prompt) - 1)));
        $this->output .= $screen;
    }

    private function configureTextMonitor(string $argument): void
    {
        if (in_array(strtoupper($argument), ['OFF', '0'], true)) {
            $wasSplit = $this->monitorPaneTop !== 0;
            $this->stopTextMonitor();
            if ($wasSplit) {
                $this->redrawMonitorView();
            }
            $this->printLine('Monitor off.');
            return;
        }
        if ($this->packet || $this->bpqTerm) {
            $this->printLine('Use MON over Telnet, SSH, or the web terminal. BPQTermTCP has its own monitor controls.');
            return;
        }
        if (!$this->packetProfile()) {
            $this->printLine('Sign in as an approved packet caller.');
            return;
        }
        if (preg_match('/^TRACE(?:\s|$)/iD', $argument)) {
            $this->configureLinkTrace($argument);
            return;
        }
        if (!preg_match('/^[1-9][0-9]{0,2}(?: +[1-9][0-9]{0,2})*$/D', $argument)) {
            $this->printLine('Use MON port [port ...], for example MON 3 4 5, or MON OFF.');
            return;
        }
        $ports = array_values(array_unique(array_map('intval', preg_split('/ +/', $argument))));
        $configured = CM_FIDO_KISS_Port_Settings::ports();
        foreach ($ports as $number) {
            $port = $configured[$number] ?? [];
            if ($number !== 1 && (empty($port['enabled']) || !in_array($port['driver'] ?? 'kiss', ['kiss', 'agw', 'vara', 'js8', 'js8net', 'js8modem'], true))) {
                $this->printLine('Port ' . $number . ' does not support frame monitoring or is disabled.');
                return;
            }
        }
        if ($ports !== $this->textMonitorPorts) {
            $this->monitorLines = [];
        }
        if ($this->linkTrace !== null) {
            $this->linkTrace = null;
            $this->monitorLines = $this->traceCursors = [];
        }
        $this->textMonitorPorts = $ports;
        $this->traceCursors = array_intersect_key($this->traceCursors, array_flip($ports));
        if ($this->splitMonitor()) {
            $this->redrawMonitorView();
        }
        $this->printLine('Monitoring ' . (count($ports) === 1 ? 'Port ' : 'Ports ')
            . implode(', ', $ports) . ' in UTC. Use MON OFF to stop.');
    }

    private function configureLinkTrace(string $argument): void
    {
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
            $this->printLine('Sysop access required for link trace.');
            return;
        }
        if (!preg_match('/^TRACE +([1-9][0-9]{0,2}) +([A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?)(?: +(PAYLOAD))?$/iD', $argument, $parts)) {
            $this->printLine('Use MON TRACE <port> <peer> [PAYLOAD] or MON OFF.');
            return;
        }
        $port = (int) $parts[1];
        $card = $port === 1 ? ['enabled' => true, 'driver' => 'axip'] : (CM_FIDO_KISS_Port_Settings::ports()[$port] ?? []);
        if (empty($card['enabled']) || !in_array($card['driver'] ?? 'kiss', ['axip', 'kiss', 'agw'], true)) {
            $this->printLine('Choose an enabled AX/IP, KISS, or BPQtoAGW port.');
            return;
        }
        $settings = (array) get_option(CM_FIDO_Packet_Mail_Settings::OPTION_NAME, []);
        $keys = $port === 1 ? ['nodecall', 'bbs_appl_call', 'chat_appl_call'] : ['nodecall'];
        $local = [];
        foreach ($keys as $key) {
            $local[] = preg_replace('/-0$/D', '', strtoupper(trim((string) ($settings[$key] ?? ''))));
        }
        $peer = preg_replace('/-0$/D', '', strtoupper($parts[2]));
        require_once __DIR__ . '/class-cm-fido-ax25-link-trace.php';
        $this->linkTrace = new CM_FIDO_AX25_Link_Trace($peer, array_filter($local), isset($parts[3]));
        $this->textMonitorPorts = [$port];
        $this->traceCursors = $this->monitorLines = [];
        if ($this->splitMonitor()) {
            $this->redrawMonitorView();
        }
        $this->printLine(sprintf('Link trace for %s on Port %d in UTC. Use MON OFF to stop.', $peer, $port));
    }

    private function configureTrace(string $line): void
    {
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) < 5 || count($parts) > 8) {
            return;
        }
        foreach ($parts as $part) {
            if (!preg_match('/^[0-9a-f]{1,16}$/iD', $part)) {
                return;
            }
        }
        if (!$this->packetProfile()) {
            $this->traceOptions = [];
            if (hexdec($parts[7] ?? '0') === 1) {
                $this->output .= "\xFF\xFF" . '0|';
            }
            return;
        }
        $wasEnabled = !empty($this->traceOptions);
        $mask = (int) hexdec(substr($parts[0], -1));
        $tx_options = (int) hexdec(substr($parts[1], -2));
        $this->traceOptions = ($mask & 1) ? [
            'tx' => ($tx_options & 1) !== 0,
            'local_time' => ($tx_options & 0x80) !== 0,
            'control' => (bool) hexdec($parts[2]),
            'nodes' => (bool) hexdec($parts[3]),
            'ui' => (bool) hexdec($parts[5] ?? '0'),
        ] : [];
        if (!$wasEnabled) {
            $this->traceCursors = [];
        }
        if (hexdec($parts[7] ?? '0') === 1) {
            $port_name = trim((string) preg_replace('/[^\x20-\x7E]|\|/', ' ', (string) ($this->station['port1_id'] ?? '')));
            $this->output .= "\xFF\xFF" . '1|1 ' . ($port_name !== '' ? substr($port_name, 0, 30) : 'AX/IP') . '|';
        }
    }

    public function wantsMonitor(): bool
    {
        return $this->bpqTerm && !$this->closing && $this->traceOptions !== [];
    }

    public function wantsTextMonitor(): bool
    {
        return $this->textMonitorPorts !== [] && !$this->closing;
    }

    public function idleExpired(int $now, int $idleSeconds): bool
    {
        return $now - $this->lastInput >= $idleSeconds && !$this->wantsMonitor()
            && !$this->wantsTextMonitor();
    }

    public function monitorPorts(): array
    {
        if ($this->wantsTextMonitor()) {
            return $this->textMonitorPorts;
        }
        return $this->wantsMonitor() ? [1] : [];
    }

    /** Only suppress a complete routine RX heartbeat, never a message or offer. */
    private static function routineJs8Heartbeat(string $line): bool
    {
        if (!preg_match('~\ARX\.(?:ACTIVITY|DIRECTED|ASSEMBLED) +(.+)\z~D', $line, $match)) {
            return false;
        }
        // Accept both raw "FROM: TO ..." and normalized "FROM > TO: ..." forms.
        $text = preg_replace('/ +\[(?:(?:SNR|dial|offset|speed)=[0-9.+-]+ *)+\]\z/D', '', $match[1]);
        return (bool) preg_match('~\A[A-Z0-9/]+(?: > @HB:|: +@HB) +(?:HEARTBEAT|HB)'
            . '(?: +[A-R]{2}[0-9]{2}(?:[A-X]{2})?)?\z~iD', $text)
            || (bool) preg_match('~\A[A-Z0-9/]+(?: > [A-Z0-9/]+:|: +[A-Z0-9/]+)'
                . ' +HEARTBEAT +SNR +[+-]?[0-9]{1,2}\z~iD', $text);
    }

    private function showJs8Event(array $event, string $generation): bool
    {
        $line = $event['js8'];
        if (preg_match('~\AJS8Modem observation \(([^)]*)\): *(.*)\z~D', $line, $observation)) {
            // Only normal heartbeat frames and plain SNR replies are routine.
            $payload = preg_replace('/ +\[(?:dial~[0-9]+Hz|rf~[0-9]+Hz|offset=-?[0-9]+Hz)(?: +(?:dial~[0-9]+Hz|rf~[0-9]+Hz|offset=-?[0-9]+Hz))*\]\z/D', '', $observation[2]);
            $routine = preg_match('~\A[A-Z0-9/]+: +(HEARTBEAT frame(?: +[A-R]{2}[0-9]{2}(?:[A-X]{2})?)?|[A-Z0-9/]+ +HEARTBEAT +SNR +[+-]?[0-9]{1,2})\z~iD', $payload);
            if (!$this->js8Console['SHOWHB'] && $routine) {
                return false;
            }
            if (!$this->js8Console['DEBUG']) {
                if (!empty($event['js8_modem_self'])) {
                    return false;
                }
                // Heartbeat and CQ have only one frame observation. Other
                // frames are shown by their complete or incomplete event.
                if ($observation[1] === 'frame observation'
                    && !preg_match('~\A[A-Z0-9/]+: +(HEARTBEAT|CQ|HB/CQ) frame(?: +[A-R]{2}[0-9]{2}(?:[A-X]{2})?)?\z~iD', $payload)) {
                    return false;
                }
                if (str_starts_with($observation[1], 'incomplete or unverified')
                    && !preg_match('~\A[A-Z0-9/]+:~iD', $payload)) {
                    return false;
                }
            }
        }
        if (isset($event['js8_complete'])) {
            unset($this->js8Console['pending'][$generation . ':' . $event['js8_complete']]);
        }
        if (isset($event['js8_mailbox'])) {
            return true;
        }
        if (!$this->js8Console['DEBUG'] && isset($event['js8_fragment'])) {
            $key = $generation . ':' . $event['js8_fragment'];
            $pending = &$this->js8Console['pending'];
            // On overflow show raw text rather than dropping unassembled traffic.
            if ((!isset($pending[$key]) && count($pending) >= 32) || count($pending[$key]['lines'] ?? []) >= 64) {
                return true;
            }
            $pending[$key]['last'] = (int) $event['time'];
            $pending[$key]['lines'][] = $line;
            return false;
        }
        if (!$this->js8Console['SHOWHB'] && self::routineJs8Heartbeat($line)) {
            return false;
        }
        if ($this->js8Console['DEBUG']) {
            return true;
        }
        if (($this->js8Console['driver'] ?? '') === 'js8modem'
            && (str_starts_with($line, 'JS8Modem heartbeat offset ')
                || str_starts_with($line, 'TX.QUEUED modem accepted request'))) {
            return false;
        }
        return !preg_match('~\A(?:TX PTT (?:on|off)$|TX\.(?:START|END|FRAME)\b|HB (?:API response|possible TX\.)'
            . '|RX protection (?:started:|updated:|extended:|ended$)|TX skipped: heartbeat .*; will retry$'
            . '|TX deferred: caller transmission, directed receive protection active$)~D', $line);
    }

    public function monitor(array $snapshot, int $port = 1): void
    {
        $textMonitor = $this->wantsTextMonitor();
        if (!in_array($port, $this->monitorPorts(), true)) {
            return;
        }
        $passiveJs8=$textMonitor && ($this->js8Console['port']??0)===$port && ($this->userId || $this->packetId) && !$this->packetProfile();
        if (!$passiveJs8 && !$this->packetProfile()) {
            $this->traceOptions = [];
            if ($this->js8Console !== null) {
                $this->closeJs8Console();
                $this->stopTextMonitor();
                $this->printLine('JS8 Console closed. Packet access is required.');
                $this->prompt();
                return;
            }
            $this->stopTextMonitor();
            return;
        }
        $generation = (string) $snapshot['generation'];
        $latest = (int) $snapshot['latest'];
        $cursor = $this->traceCursors[$port] ?? null;
        $trace = $this->linkTrace;
        if ($trace !== null && !CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
            $this->stopTextMonitor();
            return;
        }
        if ($cursor === null && $trace === null) {
            $this->traceCursors[$port] = ['generation' => $generation, 'sequence' => $latest];
            return;
        }
        $sameGeneration = ($cursor['generation'] ?? '') === $generation;
        $after = $sameGeneration ? $cursor['sequence'] : 0;
        if (!$sameGeneration) {
            $trace?->reset();
        }
        $console = $this->js8Console !== null && $this->js8Console['port'] === $port;
        $now = time();
        $poll = $console && !empty($this->js8Console['watch']) && $now >= ($this->js8Console['poll_at'] ?? 0)
            && strlen($this->output) < 16384;
        if (!$poll && $sameGeneration && $latest <= $after && (!$console || !$this->js8Console['pending'])) {
            return;
        }
        $this->traceCursors[$port] = ['generation' => $generation, 'sequence' => $latest];
        $monitorLinesBefore = $this->monitorLines;
        $outputBefore = strlen($this->output);
        $capture = $trace?->payload ? CM_FIDO_Radio_Link_Options::configured($port, true) : [];
        $showPayload = ($capture['trace_peer'] ?? '') === $trace?->peer && (int) ($capture['trace_until'] ?? 0) > $now;
        foreach ($snapshot['events'] as $event) {
            if ((int) $event['seq'] <= $after || strlen($this->output) >= 16384) {
                continue;
            }
            if ($passiveJs8 && !isset($event['js8'])) continue;
            if ($trace !== null) {
                $text = $trace->line($event, $port, $showPayload);
                if ($text !== null) {
                    foreach (explode("\n", $text) as $part) {
                        $this->printMonitorLine($part, $port);
                    }
                }
                continue;
            }
            if (isset($event['js8_control'])) {
                $controlResult = $event['js8_control'];
                if (($this->js8Console['port'] ?? 0) === $port && CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)
                    && is_array($controlResult) && in_array($controlResult['user'] ?? -1, [0, $this->userId], true)
                    && is_string($controlResult['message'] ?? null)) {
                    if (!$this->ansiDisplay() && strlen($this->output) === $outputBefore) {
                        $this->printLine('');
                    }
                    $text = 'RADIO ' . ($controlResult['line'] ?? '') . ': ' . $controlResult['message'];
                    foreach (explode("\n", wordwrap($text, max(16, $this->columns - 2), "\n", true)) as $part) {
                        $this->printMonitorLine($part, $port);
                    }
                }
                continue;
            }
            if (isset($event['js8'])) {
                if ($textMonitor && is_string($event['js8']) && (!$console || $this->showJs8Event($event, $generation))) {
                    if ($this->js8Console !== null && !$this->ansiDisplay() && strlen($this->output) === $outputBefore) {
                        $this->printLine('');
                    }
                    // Keep the observation label and its reported SNR visible
                    // within a standard 80-column JS8 Console.
                    $displayText = $event['js8'];
                    $modemObservation = $console && str_starts_with($displayText, 'JS8Modem observation (');
                    if ($modemObservation) {
                        if ($this->js8Console['DEBUG']) {
                            $displayText = 'RX OBS (' . substr($displayText, strlen('JS8Modem observation ('));
                        } elseif (preg_match('~\AJS8Modem observation \(([^)]*)\): *(.*)\z~D', $displayText, $parts)) {
                            $body = $parts[2];
                            $frequency = [];
                            if (preg_match('/ +\[((?:dial~[0-9]+Hz|rf~[0-9]+Hz|offset=-?[0-9]+Hz)(?: +(?:dial~[0-9]+Hz|rf~[0-9]+Hz|offset=-?[0-9]+Hz))*)\]\z/D', $body, $metadata)) {
                                $body = substr($body, 0, -strlen($metadata[0]));
                                if (preg_match('/(?:\A| )rf~([0-9]+)Hz(?: |\z)/D', $metadata[1], $rf)) {
                                    $frequency[] = 'freq~' . $rf[1] . 'Hz';
                                } elseif (preg_match('/(?:\A| )dial~([0-9]+)Hz(?: |\z)/D', $metadata[1], $dial)) {
                                    $frequency[] = 'dial~' . $dial[1] . 'Hz';
                                }
                                if (preg_match('/(?:\A| )offset=(-?[0-9]+)Hz(?: |\z)/D', $metadata[1], $offset)) {
                                    $frequency[] = 'offset=' . $offset[1] . 'Hz';
                                }
                            }
                            $body = preg_replace('/\b(HEARTBEAT|CQ|HB\/CQ) frame\b/', '$1', $body);
                            $status = str_starts_with($parts[1], 'incomplete or unverified') ? 'RX INCOMPLETE' : 'RX';
                            $displayText = $status . ' (unverified): ' . $body
                                . ($frequency ? ' [' . implode(' ', $frequency) . ']' : '');
                        }
                    }
                    $line = sprintf('%s JS8 %d %s', !empty($this->js8Console['local_time']) && $this->js8Console['port'] === $port
                        ? wp_date('H:i:s', (int) $event['time']) : gmdate('H:i:s', (int) $event['time']),
                        $port, $displayText);
                    // ANSI console rows are clipped; wrap modem observations so text and metadata remain visible.
                    $lines = $modemObservation ? explode("\n", wordwrap($line, max(16, $this->columns - 1), "\n", true)) : [$line];
                    foreach ($lines as $part) { $this->printMonitorLine($part, $port); }
                    if (($this->js8Console['port'] ?? 0) === $port && is_array($event['js8_mailbox'] ?? null)) {
                        $this->receiveJs8MailboxReply($event['js8_mailbox'], $port);
                    }
                }
                continue;
            }
            if (isset($event['vara'])) {
                if ($textMonitor && is_string($event['vara'])) {
                    $this->printMonitorLine(sprintf('%s VARA %d %s', gmdate('H:i:s', (int) $event['time']),
                        $port, $event['vara']), $port);
                }
                continue;
            }
            $control = (int) $event['control'];
            if (!$textMonitor && (($event['tx'] && !$this->traceOptions['tx'])
                || ($event['nodes'] && !$this->traceOptions['nodes'])
                || (!$event['ui'] && $this->traceOptions['ui'])
                || (!$event['information'] && !$event['ui'] && ($control & 0xEF) !== 0x87 && !$this->traceOptions['control']))) {
                continue;
            }
            $kind = $event['nodes'] ? 'NODES' : ($event['ui'] ? 'UI' : ($event['information'] ? 'I' : 'Control'));
            $pid = (int) $event['pid'];
            $timestamp = (int) $event['time'];
            $clock = !empty($this->traceOptions['local_time']) ? wp_date('H:i:s', $timestamp) : gmdate('H:i:s', $timestamp);
            $text = sprintf(
                "%s %s %d %s>%s %s ctl=%02X%s len=%d",
                $clock, $event['tx'] ? 'T' : 'R', $port,
                $event['from'], $event['to'], $kind, $control,
                $pid >= 0 ? sprintf(' pid=%02X', $pid) : '', $event['length']
            );
            if ($textMonitor) {
                $this->printMonitorLine($text, $port);
                continue;
            }
            // LinBPQ includes the direction selector inside each monitor record.
            $selector = $event['tx'] ? "\x5B" : "\x11";
            $this->output .= "\xFF\x1B" . $selector . self::cleanOutput($text) . "\r\xFE";
        }
        if ($console) {
            if ($poll) {
                $this->js8Console['poll_at'] = $now + 1;
                $updates = CM_FIDO_JS8_Relay_Outbox::feedback($this->userId, $this->packetId, $port, $this->js8Console['watch'], $now);
                if ($updates && !$this->ansiDisplay() && strlen($this->output) === $outputBefore) {
                    $this->printLine('');
                }
                foreach ($updates as [$when, $label]) {
                    $clock = !empty($this->js8Console['local_time']) ? wp_date('H:i:s', $when) : gmdate('H:i:s', $when);
                    $this->printMonitorLine($clock . ' ' . $label, $port);
                }
            }
            // Process completions first, including when replaying a snapshot on entry.
            $cutoff = time() - 60;
            foreach ($this->js8Console['pending'] as $key => $buffer) {
                if ($buffer['last'] >= $cutoff) {
                    continue;
                }
                unset($this->js8Console['pending'][$key]);
                if (!$this->ansiDisplay() && strlen($this->output) === $outputBefore) {
                    $this->printLine('');
                }
                foreach ($buffer['lines'] as $part) {
                    $this->printMonitorLine('[INCOMPLETE] ' . $part, $port);
                }
            }
            if ($this->ansiDisplay() && $monitorLinesBefore !== $this->monitorLines) {
                $this->drawJs8Console();
            } elseif (!$this->ansiDisplay() && strlen($this->output) !== $outputBefore) {
                $this->prompt();
                if ($this->telnetEcho && !$this->secretInput()) {
                    $this->output .= $this->line;
                }
            }
        } elseif ($this->monitorPaneTop !== 0 && $monitorLinesBefore !== $this->monitorLines) {
            $this->drawMonitorLines();
        }
    }

    private function printMonitorLine(string $text, int $port): void
    {
        if ($this->ansiDisplay() || $this->monitorSuspended()) {
            $this->monitorLines[] = [$text, $port];
            if (count($this->monitorLines) > 100) {
                array_shift($this->monitorLines);
            }
        } elseif (!$this->mail && !$this->fido) {
            $this->printLine($text);
        }
    }

    private function monitorColor(int $port): string
    {
        // Use standard bright ANSI colors first, then the extended palette.
        static $palette = null;
        $palette ??= array_merge(range(9, 14), range(16, 255), range(0, 8), [15]);
        $index = array_search($port, $this->textMonitorPorts, true);
        $color = $palette[$index];
        return $color >= 9 && $color <= 14 ? (string) (82 + $color) : '38;5;' . $color;
    }

    private function connectRemote(string $argument): void
    {
        $profile = $this->packetProfile();
        if (!$profile) {
            $this->printLine('Sign in as an approved packet caller.');
            return;
        }
        $portNumber = 1;
        if (preg_match('/^([1-9][0-9]{0,2}) +(.+)$/D', $argument, $explicit)) {
            $portNumber = (int) $explicit[1];
            $argument = $explicit[2];
        }
        if (!preg_match('/^[!-~](?:[ -~]{0,7}[!-~])?$/D', $argument)) {
            $this->printLine('Use CONNECT [port] callsign. Port 1 also accepts node aliases.');
            return;
        }
        $requested = strtoupper($argument);
        $target = $requested;
        $timeout = 50;
        if ($portNumber === 1) {
            $target = CM_FIDO_Packet_Terminal_Data::connectTarget($requested, (string) ($this->station['status_path'] ?? ''));
            if ($target === null) {
                $this->printLine('Multiple nodes use that alias. Use NODES to look up the callsign.');
                return;
            }
            $path = getenv('CM_FIDO_PORT1_TERMINAL_SOCKET') ?: '/run/cm-fido-port1/terminal.sock';
        } else {
            $port = CM_FIDO_KISS_Port_Settings::ports()[$portNumber] ?? [];
            if (empty($port['enabled'])) {
                $this->printLine('That port is unavailable for a connection. Use PORTS to list packet ports.');
                return;
            }
            if (in_array($port['driver'] ?? '', ['js8', 'js8net', 'js8modem'], true)) {
                $this->printLine('JS8 does not support connected AX.25 sessions. Use MON ' . $portNumber . '.');
                return;
            }
            if (!empty($port['listen_only'])) {
                $this->printLine('Port ' . $portNumber . ' is listen only.');
                return;
            }
            $status = CM_FIDO_KISS_Port_Status::current($port, CM_FIDO_KISS_Port_Settings::liveStatus());
            if (($status['connection_state'] ?? '') !== 'connected') {
                $this->printLine('Port ' . $portNumber . ' is not connected to its radio modem.');
                return;
            }
            if (($port['driver'] ?? '') === 'vara') {
                $timeout = 55;
                $path = CM_FIDO_KISS_Port_Settings::varaSocketPath($portNumber);
            } else {
                $timeout = max(30, (int) ceil($port['frack'] * ($port['retries'] + 1) / 1000) + 5) + 5;
                $path = CM_FIDO_KISS_Port_Status::socketPath($portNumber);
            }
        }
        if (!preg_match('/^[A-Z0-9]{1,6}(?:-(?:[0-9]|1[0-5]))?$/D', $target)) {
            $this->printLine($portNumber === 1 ? 'Unknown node alias. Use NODES to look up the destination.' : 'Use a valid callsign on radio ports.');
            return;
        }
        if (!$this->openRemoteBridge($path, $portNumber, $timeout, $target . ' ' . strtoupper((string) $profile->callsign))) {
            return;
        }
        $this->printLine($target !== $requested
            ? 'Connecting to ' . $requested . ' (' . $target . '). Use /DISCONNECT to cancel.'
            : ($portNumber === 1 ? 'Connecting. Use /DISCONNECT to cancel.'
                : 'Connecting on Port ' . $portNumber . '. Use /DISCONNECT to cancel.'));
    }

    private function openUnproto(string $argument): void
    {
        if (!$this->packetProfile()) {
            $this->printLine('Sign in as an approved packet caller.');
            return;
        }
        if (!preg_match('/^([1-9][0-9]{0,2})(?: +(.+))?$/D', $argument, $match)) {
            $this->printLine('Use UNPROTO port [destination[,digipeaters]].');
            return;
        }
        $number = (int) $match[1];
        $port = CM_FIDO_KISS_Port_Settings::ports()[$number] ?? [];
        if (empty($port['enabled']) || !empty($port['listen_only']) || empty($port['enable_unproto'])) {
            $this->printLine('UNPROTO transmission is unavailable on Port ' . $number . '.');
            return;
        }
        $status = CM_FIDO_KISS_Port_Status::current($port, CM_FIDO_KISS_Port_Settings::liveStatus());
        if (($status['connection_state'] ?? '') !== 'connected') {
            $this->printLine('Port ' . $number . ' is not connected to its KISS modem.');
            return;
        }
        $path = CM_FIDO_KISS_Port_Settings::parseUnproto($match[2] ?? (string) ($port['unproto'] ?? ''));
        if ($path === null || $path === []) {
            $this->printLine('Specify a destination and optional comma-separated digipeater callsigns.');
            return;
        }
        if ($this->openRemoteBridge(CM_FIDO_KISS_Port_Status::socketPath($number), $number, 10, 'UNPROTO ' . implode(',', $path), true)) {
            $this->printLine('Opening UNPROTO on Port ' . $number . '.');
        }
    }

    private function openRemoteBridge(string $path, int $port, int $timeout, string $request, bool $unproto = false): bool
    {
        $this->remote = @stream_socket_client('unix://' . $path, $errno, $error, 0.2);
        if ($this->remote === false) {
            $this->printLine('Port ' . $port . ' terminal bridge is unavailable.');
            return false;
        }
        $this->suspendMonitorPane();
        stream_set_blocking($this->remote, false);
        $this->remoteOutput = $request . "\n";
        $this->remotePort = $port;
        $this->remoteUnproto = $unproto;
        $this->connectDeadline = $this->remoteClock() + $timeout;
        return true;
    }

    private function refreshPresence(): void
    {
        if ($this->callsign === '' || $this->closing || $this->loginStage !== '' || time() < $this->nextPresence) {
            return;
        }
        if ($this->presenceId === '') {
            $this->presenceId = bin2hex(random_bytes(12));
        }
        $transport = $this->transportName();
        $saved = CM_FIDO_Packet_Terminal_Activity::presence($this->presenceId, $this->callsign, $transport);
        $heard_saved = $this->recordPort2Heard();
        $this->nextPresence = time() + ($saved && $heard_saved ? 15 : 1);
    }

    private function transportName(): string
    {
        if ($this->web) {
            return 'Web';
        }
        return $this->packet ? ((int) ($this->station['ax25_file_port'] ?? 1) > 1 ? 'AX.25' : 'AX/IP')
            : ($this->bpqTerm ? 'BPQTermTCP' : ($this->telnet ? 'Telnet' : 'SSH'));
    }

    private function recordPort2Heard(): bool
    {
        if ($this->packet || empty($this->station['port2_mheard']) || $this->callsign === ''
            || $this->loginStage !== '' || $this->lastInput <= $this->lastRecordedHeard) {
            return true;
        }
        if (!CM_FIDO_Packet_Terminal_Activity::recordHeard($this->callsign, $this->transportName(), $this->lastInput)) {
            return false;
        }
        $this->lastRecordedHeard = $this->lastInput;
        return true;
    }

    public function end(): void
    {
        $this->securityForm = [];
        $this->mailJob?->close();
        $this->mailJob = null;
        $this->download?->close();
        $this->download = null;
        $this->downloadConfirmed = null;
        $this->fileUpload = null;
        $this->fileBatch = [];
        $this->door?->close();
        $this->door = null;
        $this->application = [];
        $this->applicationField = '';
        $this->winlinkGateway?->close();
        $this->leaveChat();
        $this->recordPort2Heard();
        $this->closeRemote();
        if ($this->presenceId !== '') {
            CM_FIDO_Packet_Terminal_Activity::leave($this->presenceId);
            $this->presenceId = '';
        }
    }

    public function tick(): void
    {
        if (!empty($this->securityForm['submitted'])) {
            if (!$this->closing && $this->output === '') $this->submitSecurity();
            return;
        }
        if ($this->mailJob !== null) {
            if (!$this->closing) $this->pollMailJob();
            return;
        }
        if ($this->download !== null) {
            if ($this->download instanceof CM_FIDO_Terminal_Yapp) {
                // Send the initial YAPP record after the text has left this application.
                if ($this->output !== '') {
                    return;
                }
                $this->download->tick(hrtime(true) / 1e9);
            } else {
                $this->download->tick(microtime(true));
            }
            $this->pumpDownload();
            return;
        }
        $this->settleAnsiLogin();
        if ($this->readerEscapeAt > 0 && $this->readerEscapeAt <= microtime(true) && $this->displayEscape === "\x1b") {
            $this->displayEscape = '';
            $this->readerEscapeAt = 0.0;
            if ($this->reader !== null && $this->menuEnabled()) {
                $this->readerKey('ESC');
            } elseif ($this->menuBackAvailable()) {
                $this->menuBack();
            }
        }
        if ($this->winlinkGateway !== null) {
            try {
                $bytes = $this->winlinkGateway->tick(strlen($this->output) < 32768);
                $this->output .= str_replace("\xff", "\xff\xff", $bytes);
            } catch (RuntimeException $error) {
                $this->winlinkGateway->close();
                $this->closing = true;
            }
            return;
        }
        $this->refreshPresence();
        if ($this->door !== null) {
            if (($this->terminalCaller || $this->browserDoorId !== '') && time() >= $this->nextDoorAccessCheck) {
                $this->nextDoorAccessCheck = time() + 15;
                if (($this->terminalCaller && (!$this->refreshCallerAccess() || $this->pendingCaller))
                    || ($this->browserDoorId !== '' && !isset($this->availableDoors()[$this->browserDoorId]))) {
                    $this->door->close();
                }
            }
            $this->tickDoor();
            return;
        }
        if ($this->terminalCaller && $this->chatSession !== '' && !$this->refreshCallerAccess()) {
            return;
        }
        if ($this->chatSession !== '' && !$this->closing) {
            $now = time();
            if ($now >= $this->chatNextPresence) {
                $this->chatNextPresence = $now + 15;
                if ($this->chatDisplay['alerts']) {
                    $users = $this->chatTopicUsers();
                    $joined = array_diff_key($users, $this->chatSeenUsers);
                    if ($joined !== []) {
                        $this->clearChatInput();
                        foreach ($joined as $label) {
                            $this->output .= "\x07";
                            $this->printLine($label . ' joined Chat.');
                        }
                        if ($this->ansiChat()) {
                            $this->prompt();
                        }
                    }
                    $this->chatSeenUsers = $users;
                }
                if (!CM_FIDO_Packet_Chat::enabled()
                    || !CM_FIDO_Packet_Chat::touch($this->chatSession, $this->chatActor, $this->callsign, $this->chatTopic)) {
                    $this->clearChatInput();
                    $this->leaveChat();
                    $this->printLine('CHAT is not available.');
                    $this->prompt();
                }
            }
            if ($this->chatSession !== '' && $this->chatKeepaliveAt && $now >= $this->chatKeepaliveAt && $this->output === '' && $this->line === '') {
                $this->chatKeepaliveAt = $now + 600;
                $this->clearChatInput();
                $this->printLine('[Chat keepalive]');
                $this->prompt();
            }
            if ($this->chatSession !== '' && $now >= $this->chatNextPoll && $this->output === '' && ($this->line === '' || $this->ansiChat())) {
                $this->readChat();
            }
        }
        if (($this->awaitingIdentity && time() - $this->lastInput >= 5)
            || ($this->loginStage !== '' && time() - $this->lastInput >= 60)) {
            $this->closing = true;
        }
        if (!is_resource($this->remote) || $this->closing) {
            return;
        }
        if ($this->remoteOutput !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Preserve partial writes to the remote terminal socket.
            $written = @fwrite($this->remote, $this->remoteOutput);
            if ($written === false) {
                $this->remoteEnded();
                return;
            }
            $this->remoteOutput = substr($this->remoteOutput, $written);
        }
        if (strlen($this->output) >= 32768) {
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read directly from the nonblocking remote terminal socket.
        $input = @fread($this->remote, 4096);
        if ($input === false || ($input === '' && feof($this->remote))) {
            $this->remoteEnded();
            return;
        }
        if (!$this->remoteConnected) {
            $this->remoteInput .= $input;
            $end = strpos($this->remoteInput, "\n");
            if ($end === false) {
                if (strlen($this->remoteInput) > 256 || $this->remoteClock() >= $this->connectDeadline) {
                    $this->remoteEnded();
                }
                return;
            }
            $response = substr($this->remoteInput, 0, $end);
            if ($response !== 'OK') {
                $this->remoteEnded($response);
                return;
            }
            $input = substr($this->remoteInput, $end + 1);
            $this->remoteInput = '';
            $this->remoteConnected = true;
            $this->printLine($this->remoteUnproto
                ? 'UNPROTO on Port ' . $this->remotePort . '. Enter a line to send. Use /EX to return.'
                : 'Connected on Port ' . $this->remotePort . '. Use /DISCONNECT to return.');
        }
        if ($input !== '') {
            $this->lastInput = time();
            if ($this->remoteCr && strncmp($input, "\n", 1) === 0) {
                $input = substr($input, 1);
            }
            $this->remoteCr = substr($input, -1) === "\r";
            if ($this->bpqTerm) {
                $input = str_replace(["\xFE", "\xFF"], '', $input);
            }
            $text = self::cleanOutput(str_replace(["\r\n", "\r"], "\n", $input));
            $end = ($this->packet || $this->bpqTerm) ? "\r" : ($this->telnet ? "\r\n" : "\n");
            $this->output .= str_replace("\n", $end, $text);
        }
    }

    private function remoteClock(): float
    {
        return $this->remotePort === 1 ? time() : hrtime(true) / 1e9;
    }

    private function remoteEnded(string $message = ''): void
    {
        $wasConnected = $this->remoteConnected;
        $unproto = $this->remoteUnproto;
        $failure = $unproto ? 'UNPROTO closed on Port ' . $this->remotePort . '.'
            : ($wasConnected ? 'Remote node disconnected.' : 'Port ' . $this->remotePort . ' connection failed.');
        $this->closeRemote();
        $this->printLine("\n" . ($message !== '' ? $message : $failure));
        if (!$unproto && $wasConnected && $this->station['close_on_disconnect']) {
            $this->closing = true;
        } else {
            $this->prompt();
        }
    }

    public function closeRemote(): void
    {
        if (is_resource($this->remote)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the remote terminal socket.
            fclose($this->remote);
            $this->remote = null;
            $this->resumeMonitorPane();
        }
        $this->remote = null;
        $this->remoteInput = $this->remoteOutput = '';
        $this->remoteConnected = $this->remoteCr = $this->remoteUnproto = false;
    }

    private static function cleanOutput(string $text): string
    {
        // Keep text and spacing; discard remote terminal escape/control bytes.
        $text = preg_replace('/[\x{80}-\x{9f}]/u', '', $text) ?? $text;
        return (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);
    }

    private function displayPreferenceKey(): string
    {
        $reset=$this->interactiveGuide() && class_exists(CM_FIDO_Services::class) && !$this->recordPromptOnly;
        return ($reset?'cm_fido_terminal_display_v2_':'cm_fido_terminal_display_') . $this->displayTransport;
    }

    private function loadDisplayPreference(): void
    {
        $preferences = $this->callerPreferences();
        if (isset($preferences['menus'])) {
            $this->menuMode = $preferences['menus'] === 'menu';
        }
        if ($this->interactiveGuide()) {
            // Presentation only. A linked Packet record supersedes imported BPQ flags.
            if ($this->recordPromptOnly === null) {
                $this->recordPromptOnly = $this->expert;
                if (class_exists(CM_FIDO_Services::class) && ($this->userId || $this->packetId)) {
                    $this->recordPromptOnly=CM_FIDO_Services::station($this->userId,$this->packetId);
                } elseif ($this->userId) {
                    $profile = $this->packetProfile();
                    $this->recordPromptOnly = $this->expert || !empty($profile->expert) || !empty($profile->bbs_user);
                } elseif ($this->packetId) {
                    $identity = CM_FIDO_BPQ_Import::identity_by_id($this->packetId);
                    $flags = CM_FIDO_BPQ_Import::profile_flags((int)($identity->source_flags ?? 0));
                    $this->recordPromptOnly = $this->expert || $flags['expert'] || $flags['bbs_user'];
                }
            }
            $previousExpert = $this->expert;
            $this->expert = $this->recordPromptOnly || ($preferences['help'] ?? 'normal') === 'expert';
            if ($this->expert) { $this->menuMode = false; }
            elseif ($previousExpert && !isset($preferences['menus'])) { $this->menuMode = true; }
        } elseif (isset($preferences['help'])) {
            $this->expert = $preferences['help'] === 'expert';
        }
        if ($this->displayTransport === '') {
            return;
        }
        $key = $this->displayPreferenceKey();
        $saved = $this->userId > 0 && function_exists('get_user_meta')
            ? get_user_meta($this->userId, $key, true)
            : ($this->packetId > 0 ? get_option($key . '_' . $this->packetId, '') : '');
        if (isset($preferences['display']) && $preferences['display'] !== 'auto') {
            $saved = strtoupper($preferences['display']);
        }
        if (in_array($saved, ['ASCII', 'CP437', 'UTF8'], true)) {
            $this->display = $saved;
        } elseif ($this->displayTransport === 'telnet') {
            $this->display = $this->detectedTelnetDisplay();
        }
    }

    private function detectedTelnetDisplay(): string
    {
        $type = strtoupper((string) $this->terminalType);
        if (in_array($type, ['ANSI', 'ANSI-BBS', 'SYNCTERM', 'ICYTERM', 'ICY-TERM', 'NETRUNNER'], true)) {
            return 'CP437';
        }
        if ($this->charsetState === 'utf8' || preg_match('/^(?:ANSI|VT100|VT102|SCREEN|TMUX|LINUX|RXVT)[-._+]UTF-?8$/D', $type)) {
            return 'UTF8';
        }
        return preg_match('/^(?:XTERM(?:-|$)|VT220(?:-|$))/D', $type) ? 'UTF8' : 'ASCII';
    }

    private function effectiveDisplay(): string
    {
        // Explicitly non-ANSI clients must not inherit a graphical preference
        // from an earlier Telnet connection.
        if (in_array($this->displayTransport, ['ssh', 'telnet'], true) && strtoupper((string) $this->terminalType) === 'DUMB') {
            return 'ASCII';
        }
        // Browser and SSH terminals, and Telnet clients advertising a modern
        // UTF-8 terminal type, must receive Unicode rather than raw DOS bytes.
        if ($this->display === 'CP437' && (in_array($this->displayTransport, ['web', 'ssh'], true)
            || ($this->displayTransport === 'telnet' && $this->detectedTelnetDisplay() === 'UTF8'))) {
            return 'UTF8';
        }
        if ($this->display === 'CP437' && $this->displayTransport === 'telnet' && (!$this->binaryOutput || !$this->binaryInput)) {
            return 'ASCII';
        }
        return $this->display;
    }

    private function ansiDisplay(): bool
    {
        return $this->displayTransport !== '' && $this->effectiveDisplay() !== 'ASCII';
    }

    private function chooseMenus(bool $show): void
    {
        $this->menuMode=$show;
        if ($this->interactiveGuide() && !$this->recordPromptOnly && class_exists(CM_FIDO_Services::class)) {
            CM_FIDO_Caller_Settings::save($this->userId,$this->packetId,['menus'=>$show?'menu':'text']);
        }
    }

    private function menuEnabled(): bool
    {
        return $this->menuMode && $this->ansiDisplay();
    }

    private function automaticMenuEnabled(): bool
    {
        return !$this->expert && $this->menuEnabled();
    }

    private function showNativeMenu(): void
    {
        if ($this->fido) {
            $this->dispatchFido('?', '');
        } elseif ($this->mail) {
            $this->dispatchMail('?', '');
        } else {
            $this->showNodeScreen();
        }
    }

    /** Redraw the active menu in the selected encoding without losing its location. */
    private function changeDisplay(string $argument): void
    {
        $this->leaveScreenArtwork();
        $selected = $this->selectDisplay($argument);
        if (!$selected) {
            $this->reader = null;
            $this->displayLines = [];
            // Do not erase the requested status with a full-screen repaint.
            if ($this->menuEnabled() && $this->menu !== []) {
                $this->drawMenu(false);
            }
            $this->prompt();
            return;
        }
        $this->reader = null;
        $this->displayLines = [];
        if ($this->automaticMenuEnabled()) {
            if ($this->doorsMenu) {
                $this->showDoors(true);
                return;
            } elseif ($this->menu !== []) {
                $this->drawMenu(true);
            } elseif ($this->filesMenu) {
                $this->showFilesScreen();
            } else {
                $this->openMenu(true);
            }
        } else {
            $this->menu = [];
            $this->areaMenuTitle = '';
            $this->areaCounts = false;
            if (!$this->expert && $this->menuMode && !$this->ansiDisplay()) {
                if ($this->doorsMenu) {
                    $this->showDoors(false);
                    return;
                } elseif ($this->filesMenu) {
                    $this->showFilesScreen();
                } else {
                    $this->showNativeMenu();
                }
            }
        }
        $this->prompt();
    }

    private function selectDisplay(string $argument): bool
    {
        $mode = strtoupper($argument);
        if ($mode === 'UTF-8') {
            $mode = 'UTF8';
        } elseif ($mode === 'TEXT') {
            $mode = 'ASCII';
        } elseif ($mode === 'ANSI') {
            $mode = 'CP437';
        }
        $selected = in_array($mode, ['ASCII', 'CP437', 'UTF8'], true);
        if ($selected) {
            $this->display = $mode;
            $key = $this->displayPreferenceKey();
            if ($this->userId > 0 && function_exists('update_user_meta')) {
                update_user_meta($this->userId, $key, $mode);
            } elseif ($this->packetId > 0) {
                update_option($key . '_' . $this->packetId, $mode, false);
            }
        }
        $active = $this->effectiveDisplay();
        if ($active === 'ASCII') {
            $this->suspendMonitorPane();
        } else {
            $this->resumeMonitorPane();
        }
        $this->printLine('DISPLAY TEXT (ASCII) / ANSI (CP437) / UTF8. Active: ' . $active
            . ($active === $this->display ? '.' : ' (selected ' . $this->display . ').'));
        if ($this->display === 'CP437' && $active === 'ASCII') {
            $this->printLine('ANSI (CP437) requires Telnet BINARY in both directions.');
        } elseif ($this->ansiDisplay()) {
            $this->printLine('Use MENU for arrow keys and enabled custom screens; MENU OFF or DISPLAY TEXT (ASCII) restores text commands.');
        }
        return $selected;
    }

    private function resizeDisplay(int $columns, int $rows): void
    {
        if ($columns > 0) {
            $this->columns = max(20, min(240, $columns));
        }
        if ($rows > 0) {
            $this->rows = max(8, min(100, $rows));
        }
        if ($this->screenArtworkActive && ($this->columns < 80 || $this->rows < 25)) {
            $this->leaveScreenArtwork();
            if ($this->menu !== []) {
                $this->drawMenu(true);
                $this->prompt();
            }
        }
        if ($this->js8Console !== null && $this->ansiDisplay()) {
            $this->drawJs8Console();
            return;
        }
        if ($this->splitMonitor()) {
            $this->redrawMonitorView();
            if ($this->reader === null) {
                if ($this->doorsMenu) {
                    $this->output .= 'DOORS> ';
                } elseif ($this->draft !== null) {
                    $this->composePrompt();
                } else {
                    $this->prompt();
                }
                if (!$this->web && $this->chatSession === '' && !$this->secretInput()) {
                    $this->output .= $this->encodeDisplay($this->line);
                }
            }
        }
    }

    private function displayInput(string $byte): bool
    {
        if ($this->displayTransport === '') {
            return false;
        }
        $shortcuts = $this->js8Console === null && $this->loginStage === '' && $this->draft === null
            && $this->chatSession === '' && !is_resource($this->remote);
        if (!$shortcuts && $this->js8Console === null && !$this->ansiChat() && $this->displayTransport !== 'ssh') {
            return false;
        }
        if ($this->displayShortcutUntil > 0.0) {
            $attached = microtime(true) <= $this->displayShortcutUntil;
            $this->displayShortcutUntil = 0.0;
            if ($attached && ($byte === "\r" || $byte === "\n")) {
                $this->afterCr = $byte === "\r";
                return true;
            }
        }
        $reading = $shortcuts && $this->reader !== null && $this->menuEnabled();
        if ($byte === "\x1b") {
            $this->readerEscapeAt = ($reading || ($shortcuts && $this->menuBackAvailable())) && $this->line === '' ? microtime(true) + 0.18 : 0.0;
            $this->afterCr = false;
            $this->displayEscape = $byte;
            return true;
        }
        if ($this->displayEscape !== '') {
            $this->readerEscapeAt = 0.0;
            if ($byte === "\r" || $byte === "\n") {
                $this->displayEscape = '';
                return false;
            }
            $this->displayEscape .= $byte;
            if (preg_match('/^\x1b(?:\[|O)[0-9;]{0,14}$/D', $this->displayEscape)) {
                return true;
            }
            $sequence = $this->displayEscape;
            $this->displayEscape = '';
            if ($this->displayTransport === 'ssh' && preg_match('/^\x1b\[8;([0-9]{1,5});([0-9]{1,5})t$/D', $sequence, $size)) {
                $this->resizeDisplay((int) $size[2], (int) $size[1]);
            } elseif ($shortcuts && $this->menuBackAvailable()
                && in_array($sequence, ["\x1b[27~", "\x1b[D", "\x1bOD"], true)) {
                $this->menuBack();
            } elseif ($reading && $this->line === '' && $this->displayTransport === 'web' && $sequence === "\x1b[28~") {
                $this->readerKey('REFRESH');
            } elseif ($reading && $this->line === '' && preg_match('/^\x1b(?:\[|O)([ABCD]|[56]~|27~)$/D', $sequence, $key)) {
                $this->readerKey(['A' => 'UP', 'B' => 'DOWN', 'C' => 'N', 'D' => 'P', '5~' => 'PGUP', '6~' => 'PGDN', '27~' => 'ESC'][$key[1]]);
            } elseif ($shortcuts && $this->line === '' && preg_match('/^\x1b(?:\[|O)([AB]|[56]~)$/D', $sequence, $key)) {
                $direction = in_array($key[1], ['A', '5~'], true) ? -1 : 1;
                if ($this->menu !== []) {
                    if (strlen($key[1]) > 1) {
                        $this->menuIndex = max(0, min(count($this->menu) - 1, $this->menuIndex + $direction * $this->menuPageSize()));
                    } else {
                        $this->menuIndex = ($this->menuIndex + $direction + count($this->menu)) % count($this->menu);
                    }
                    $this->drawMenu(true);
                    $this->prompt();
                } elseif ($this->displayLines !== []) {
                    $pageSize = $this->mailPageSize();
                    $next = max(0, $this->displayOffset + $direction * $pageSize);
                    if ($next < count($this->displayLines) && $next !== $this->displayOffset) {
                        $this->displayOffset = $next;
                        $this->drawMailPage();
                    }
                }
            }
            return true;
        }
        if ($reading && $this->line === '') {
            if ($byte === "\r" || ($byte === "\n" && !$this->afterCr)) {
                $this->afterCr = $byte === "\r";
                $this->readerKey('ENTER');
                return true;
            }
            $key = strtoupper($byte);
            $detail = $this->reader['message'] !== null;
            if ($byte === ' ') {
                $this->afterCr = false;
                $this->readerKey('PGDN');
                return true;
            }
            if (in_array($key, $detail ? ['N', 'P', 'H', 'R'] : ['U'], true)) {
                $this->displayShortcutUntil = microtime(true) + 0.25;
                $this->afterCr = false;
                $this->readerKey($key);
                return true;
            }
        }
        if ($shortcuts && $this->menu !== [] && $this->areaMenuTitle === '' && $this->line === ''
            && count($this->menu) <= 9) {
            $number = strpos('123456789', $byte);
            $index = $number === false ? false : $number + ($this->builtInGuide && count($this->treePath) > 1 ? 1 : 0);
            if ($index !== false && isset($this->menu[$index])) {
                $this->displayShortcutUntil = microtime(true) + 0.25;
                $this->afterCr = false;
                $this->activateScreenEntry($this->menu[$index][1]);
                return true;
            }
        }
        if ($shortcuts && $this->menu !== [] && $this->line === ''
            && ($byte === "\r" || ($byte === "\n" && !$this->afterCr))) {
            $this->afterCr = $byte === "\r";
            $this->activateScreenEntry($this->menu[$this->menuIndex][1]);
            return true;
        }
        return false;
    }

    public function browserReaderMode(): string
    {
        if ($this->displayTransport !== 'web' || !$this->menuEnabled() || $this->draft !== null || $this->reader === null) {
            return '';
        }
        return $this->reader['message'] === null ? 'list' : 'detail';
    }

    public function browserDoorActive(): bool
    {
        return $this->displayTransport === 'web' && $this->door !== null;
    }

    public function browserDoorMode(): string
    {
        return $this->browserDoorActive() ? ($this->browserGeneralDoor ? 'door-general' : 'door') : '';
    }

    private function canUseDoors(): bool
    {
        $browser = $this->displayTransport === 'web';
        return $this->serviceEnabled('doors') && ($browser || in_array($this->displayTransport, ['telnet', 'ssh'], true))
            && !$this->pendingCaller && ($this->userId > 0 || $this->packetId > 0)
            && class_exists('CM_FIDO_Door_Settings')
            && (!$browser || CM_FIDO_Terminal_Callers::verified($this->userId, $this->packetId))
            && ($this->fleetPlayer() !== null || array_filter(CM_FIDO_Door_Settings::settings(), static fn(array $door): bool => $door['enabled']
                && (!$browser || CM_FIDO_Door_Settings::browser_compatible($door))) !== []);
    }

    private function fleetPlayer(): ?string
    {
        return !$this->pendingCaller && class_exists('CM_FIDO_Fleet')
            ? CM_FIDO_Fleet::player($this->userId, $this->packetId) : null;
    }

    private function fleetCommand(string $argument): void
    {
        $player = $this->fleetPlayer();
        if ($player === null) {
            $this->printLine('An approved caller account is required for Signal Fleet.');
        } else {
            $result = CM_FIDO_Fleet_Commands::run($player, $argument, time(), false, $this->ansiDisplay());
            if ($this->ansiDisplay()) {
                // The game emits only its own SGR colors and approved callsign labels.
                $this->output .= str_replace("\n", "\r\n", $result['text']) . "\r\n";
            } else {
                $this->printLine($result['text']);
            }
        }
        $this->prompt();
    }

    private function availableDoors(): array
    {
        if (!$this->canUseDoors()) {
            return [];
        }
        $browser = $this->displayTransport === 'web';
        $mode = $this->ansiDisplay() ? 'ansi' : 'text';
        return array_filter(CM_FIDO_Door_Settings::settings(),
            static fn(array $door): bool => $door['enabled'] && in_array($door['mode'], ['both', $mode], true)
                && (!$browser || CM_FIDO_Door_Settings::browser_compatible($door)));
    }

    private function showDoors(bool $clear, string $notice = ''): void
    {
        $this->menu = $this->displayLines = [];
        $this->areaMenuTitle = '';
        $this->areaCounts = false;
        $this->menuIndex = 0;
        $doors = $this->availableDoors();
        $fleet = $this->fleetPlayer() !== null;
        $this->doorsShown = array_keys($doors);
        if ($fleet) {
            $this->doorsShown[] = 'fleet';
        }
        if ($this->menuEnabled()) {
            foreach ($doors as $id => $door) {
                $this->menu[] = [$door['title'] . ' (GAME ' . $door['shortname'] . ')', 'RUN-DOOR ' . $id];
            }
            if ($fleet) {
                $this->menu[] = ['Signal Fleet (GAME FLEET)', 'RUN-DOOR fleet'];
            }
            $this->menu[] = ['Return to node', 'NODE'];
            $this->menu[] = ['Text commands', 'MENU OFF'];
            $this->drawMenu($clear && $notice === '');
        } else {
            foreach (array_values($doors) as $index => $door) {
                $this->printLine(($index + 1) . '  ' . $door['title'] . ' (GAME ' . $door['shortname'] . ')');
            }
            if ($fleet) {
                $this->printLine((count($doors) + 1) . '  Signal Fleet (GAME FLEET)');
            }
            $this->printLine('L or LIST lists doors. Enter a door number to play, or NODE to return. HELP shows door controls.');
        }
        if ($this->doorsShown === []) {
            $this->printLine('No doors available for this display mode.');
        }
        if ($notice !== '') {
            $this->printLine($notice);
        }
        $this->prompt();
    }

    private function dispatchDoors(string $command, string $argument): void
    {
        switch ($command) {
            case 'BYE':
            case 'QUIT':
            case 'Q':
                $this->printLine('73');
                $this->closing = true;
                return;
            case 'NODE':
            case 'BACK':
                $this->doorsMenu = false;
                $this->menu = [];
                if ($this->automaticMenuEnabled()) {
                    $this->openMenu(true);
                } elseif (!$this->expert && $this->menuMode) { $this->showCustomMenu(false); }
                $this->prompt();
                return;
            case 'MENU':
                $this->chooseMenus(strcasecmp($argument, 'OFF') !== 0);
                $this->showDoors($this->menuEnabled());
                return;
            case 'RUN-DOOR':
                $this->launchDoor($argument);
                return;
            case 'PLAY':
                $number = $argument === '' ? '1' : $argument;
                $this->launchDoor(ctype_digit($number) ? ($this->doorsShown[(int) $number - 1] ?? '') : '');
                return;
            case '':
            case 'HELP':
                $this->printLine('DOORS: LIST or L, PLAY number, NODE or BACK. Use the game’s quit command to return; Ctrl+C, Ctrl+Z and other interrupt/control keys are blocked. Disconnect to end the session. Browser access is enabled separately by the sysop.');
                $this->prompt();
                return;
            case 'L':
            case 'LIST':
            case '?':
                break;
            default:
                if (ctype_digit($command)) {
                    $this->launchDoor($this->doorsShown[(int) $command - 1] ?? '');
                    return;
                }
                $this->printLine('Unknown door command.');
        }
        $this->showDoors(false);
    }

    /** A web game ticket selects a catalog ID, never a line of terminal input. */
    public function startBrowserDoor(string $id): void
    {
        if (!$this->web || $this->displayTransport !== 'web' || $this->closing || $this->door !== null) return;
        $door = CM_FIDO_Door_Settings::settings()[$id] ?? null;
        if (!$door || !$door['enabled'] || !CM_FIDO_Door_Settings::browser_compatible($door) || !$this->canUseDoors()) {
            $this->printLine('Game unavailable.');
            return;
        }
        // Match a single-mode game without changing the saved caller preference.
        if ($door['mode'] !== 'both') $this->display = $door['mode'] === 'text' ? 'ASCII' : 'UTF8';
        $this->doorsMenu = true;
        $this->menu = $this->displayLines = $this->doorsShown = [];
        $this->output = '';
        $this->launchDoor($id);
    }

    private function launchDoor(string $id): void
    {
        if ($id === 'fleet' && $this->canUseDoors() && $this->fleetPlayer() !== null) {
            $this->menu = [];
            $this->fleetCommand('HELP');
            return;
        }
        $door = $this->availableDoors()[$id] ?? null;
        if ($door === null) {
            $this->printLine('This door is unavailable.');
            $this->showDoors(false);
            return;
        }
        try {
            $this->door = CM_FIDO_Terminal_Door::start($id, $door, $this->userId, $this->packetId, $this->ansiDisplay());
            $this->browserDoorId = $this->displayTransport === 'web' ? $id : '';
            $this->browserGeneralDoor = $this->browserDoorId !== '' && $door['program'] !== 'tic-tac-toe/play.php';
            $this->doorDriver = $door['driver'];
            $this->doorEncoding = $door['encoding'];
            $this->doorInputTail = $this->doorOutputTail = '';
            $this->doorAfterLaunch = $this->afterCr;
            $this->doorShortcutUntil = $this->displayShortcutUntil;
            $this->doorOutputCr = false;
            $this->doorPlainEscape = $this->doorPromptTail = '';
            $this->doorPlainRedraw = $this->doorEcho = $this->doorInputCr = false;
            $this->doorEchoColumns = $this->doorInputEscape = 0;
            $this->afterCr = false;
            $this->displayShortcutUntil = 0.0;
            $this->nextDoorAccessCheck = time() + 15;
            $this->suspendMonitorPane();
            if ($this->ansiDisplay()) {
                $this->output .= "\x1b[0m\x1b[2J\x1b[H";
            }
            return;
        } catch (RuntimeException $error) {
            $this->printLine($error->getMessage());
        }
        $this->showDoors(false);
    }

    private function relayDoorInput(string $bytes): void
    {
        $display = $this->effectiveDisplay();
        $encoding = $this->doorDriver === 'usurper' ? 'UTF8' : $this->doorEncoding;
        if ($display === 'CP437' && $encoding === 'UTF8') {
            $bytes = self::convertDisplayText($bytes, 'CP437', 'UTF-8');
        } elseif ($display === 'UTF8' && $encoding === 'CP437') {
            $bytes = self::splitDoorUtf8($this->doorInputTail, $bytes);
            $bytes = self::convertDisplayText($bytes, 'UTF-8', 'CP437');
        }
        if ($bytes !== '') {
            $this->door->input($bytes);
        }
    }

    private static function splitDoorUtf8(string &$tail, string $bytes): string
    {
        $bytes = $tail . $bytes;
        $tail = '';
        if (preg_match('/(?:[\xc2-\xdf]|[\xe0-\xef][\x80-\xbf]{0,1}|[\xf0-\xf4][\x80-\xbf]{0,2})$/D',
            $bytes, $partial, PREG_OFFSET_CAPTURE)) {
            $tail = $partial[0][0];
            $bytes = substr($bytes, 0, $partial[0][1]);
        }
        return $bytes;
    }

    private function observeDoorPrompt(string $bytes): void
    {
        // Usurper 1.3.17 saves the cursor at the start of a redirected line read.
        // Password reads use the same marker, so echo only known non-secret prompts.
        $tail = $this->doorPromptTail . $bytes;
        $marker = strrpos($tail, "\x1b[s");
        if ($marker !== false) {
            $prefix = substr($tail, 0, $marker);
            $line = substr($prefix, (int) strrpos("\n" . $prefix, "\n"));
            $line = trim((string) preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]/', '', $line));
            $this->doorEcho = in_array($line, [
                'Your choice:', 'Choice:', 'Character name:', 'Choose your name:', 'Enter new character name:',
                'Username:', 'Enter your name:', 'Enter your character\'s name:',
            ], true);
            $this->doorEchoColumns = 0;
            $tail = substr($tail, $marker + 3);
        }
        $this->doorPromptTail = substr($tail, -256);
    }

    private function echoDoorInput(string $byte): void
    {
        $afterCr = $this->doorInputCr;
        $this->doorInputCr = $byte === "\r";
        if ($afterCr && ($byte === "\n" || $byte === "\0")) {
            return;
        }
        if ($byte === "\r" || $byte === "\n") {
            if ($this->doorEcho && $this->telnetEcho) {
                $this->output .= $this->telnet ? "\r\n" : "\n";
            }
            // Pasted text for the next prompt must wait for a new echo decision.
            $this->doorEcho = false;
            $this->doorEchoColumns = $this->doorInputEscape = 0;
            return;
        }
        if (!$this->doorEcho || !$this->telnetEcho || strlen($this->output) >= 32768) {
            return;
        }
        if ($byte === "\x1b") {
            $this->doorInputEscape = 1;
        } elseif ($this->doorInputEscape === 1) {
            $this->doorInputEscape = ($byte === '[' || $byte === 'O') ? 2 : 0;
        } elseif ($this->doorInputEscape === 2) {
            if (ord($byte) >= 0x40) {
                $this->doorInputEscape = 0;
            }
        } elseif ($byte === "\x08" || $byte === "\x7f") {
            if ($this->doorEchoColumns > 0) {
                $this->doorEchoColumns--;
                if (!$this->ansiDisplay()) {
                    $this->output .= "\x08 \x08";
                }
                // ANSI uses Usurper's own cursor restore and redraw.
            }
        } elseif (ord($byte) >= 32) {
            if ($this->effectiveDisplay() !== 'UTF8' || (ord($byte) & 0xc0) !== 0x80) {
                $this->doorEchoColumns++;
            }
            $this->output .= $this->telnet && $byte === "\xff" ? "\xff\xff" : $byte;
        }
    }

    private function plainDoorOutput(string $bytes): string
    {
        $bytes = $this->doorPlainEscape . $bytes;
        $this->doorPlainEscape = '';
        if (preg_match('/\x1b(?:\[[0-?]{0,16}[ -\/]{0,4})?$/D', $bytes, $tail, PREG_OFFSET_CAPTURE)) {
            $this->doorPlainEscape = $tail[0][0];
            $bytes = substr($bytes, 0, $tail[0][1]);
        }
        $plain = '';
        foreach (preg_split('/(\x1b\[[0-?]*[ -\/]*[@-~])/', $bytes, -1, PREG_SPLIT_DELIM_CAPTURE) as $index => $part) {
            if ($index % 2 === 1) {
                if ($part === "\x1b[u" || $part === "\x1b[K") {
                    $this->doorPlainRedraw = $part === "\x1b[u";
                }
            } elseif (!$this->doorPlainRedraw) {
                $plain .= $part;
            } elseif (($newline = strpos($part, "\n")) !== false) {
                $this->doorPlainRedraw = false;
                $plain .= substr($part, $newline);
            }
        }
        return self::cleanOutput($plain);
    }

    private function encodeDoorOutput(string $text): string
    {
        // The original PC glyph slots for these symbols overlap terminal control bytes.
        // Preserve the board layout with single-column substitutes in legacy display modes.
        if ($this->effectiveDisplay() !== 'UTF8') {
            $text = strtr($text, [
                '♠' => 'S', '♥' => 'H', '♦' => 'D', '♣' => 'C',
                '←' => '<', '◀' => '<', '◄' => '<',
                '→' => '>', '▶' => '>', '►' => '>',
                '↑' => '^', '▲' => '^', '↓' => 'v', '▼' => 'v',
            ]);
        }
        return $this->encodeDisplay($text);
    }

    private function tickDoor(): void
    {
        $bytes = $this->door->tick(strlen($this->output) < 32768);
        if ($bytes !== '') {
            if ($this->doorDriver === 'usurper') {
                $this->observeDoorPrompt($bytes);
            }
            if (!$this->ansiDisplay()) {
                $bytes = $this->plainDoorOutput($bytes);
            }
            if ($this->telnet && $bytes !== '') {
                $endsWithCr = str_ends_with($bytes, "\r");
                $wire = (string) preg_replace('/(?<!\r)\n/', "\r\n", ($this->doorOutputCr ? "\r" : '') . $bytes);
                $bytes = $this->doorOutputCr ? substr($wire, 1) : $wire;
                $this->doorOutputCr = $endsWithCr;
            }
            $text = $this->doorEncoding === 'CP437' ? self::convertDisplayText($bytes, 'CP437', 'UTF-8')
                : self::splitDoorUtf8($this->doorOutputTail, $bytes);
            $this->output .= $this->encodeDoorOutput($text);
        }
        if (!$this->door->finished()) {
            return;
        }
        $notice = $this->door->notice();
        $this->door = null;
        $this->browserDoorId = '';
        $this->browserGeneralDoor = false;
        if ($this->closing) {
            return;
        }
        $this->output .= $this->ansiDisplay() ? "\x1b[0m\x1b[?25h\x1b[2J\x1b[H" : "\x0c";
        $this->resumeMonitorPane();
        if ($this->expert) {
            $this->menu = [];
            if ($notice !== '') {
                $this->printLine($notice);
            }
            $this->prompt();
        } else {
            $this->showDoors(false, $notice);
        }
    }

    private function screenContext(): ?string
    {
        if ($this->treeVisible && $this->treePath && !$this->mail && !$this->fido && !$this->filesMenu && !$this->doorsMenu) {
            if ($this->builtInGuide) { return 'node'; }
            return 'tree-' . end($this->treePath);
        }
        if ($this->areaMenuTitle !== '') {
            return $this->areaScreen ?: null;
        }
        if ($this->doorsMenu) { return 'doors'; }
        if ($this->filesMenu) { return 'files'; }
        if ($this->fido) {
            $child = $this->fidoArea === '' ? 'netmail' : 'echomail';
            return CM_FIDO_Terminal_Screens::settings($child)['custom'] || !CM_FIDO_Terminal_Screens::settings('fido')['custom'] ? $child : 'fido';
        }
        if ($this->mail) {
            $child = $this->bulletinArea === '' ? 'personal' : 'bulletins';
            return CM_FIDO_Terminal_Screens::settings($child)['custom'] || !CM_FIDO_Terminal_Screens::settings('packet')['custom'] ? $child : 'packet';
        }
        return 'node';
    }

    private function screenEntries(string $screen): array
    {
        $available = [];
        foreach (CM_FIDO_Terminal_Screens::entries($screen) as $command => $label) {
            if ($screen === 'node' && $this->pendingCaller && $this->interactiveGuide()
                && !in_array($command, ['BBS', 'FIDO', '?', 'MENU OFF', 'BYE'], true)) { continue; }
            $show = $screen === 'files' || match ($command) {
                'MAIL', 'NEWMAIL', 'SETTINGS' => $this->userId > 0 || $this->packetId > 0,
                'FILES' => $this->fileCaller() !== null,
                'SYSOP MENU' => CM_FIDO_Packet_Terminal_Data::isSysop($this->userId),
                'DOORS' => $this->canUseDoors(),
                'MENU OFF' => $this->menuEnabled(),
                'CHAT' => !$this->pendingCaller,
                default => true,
            };
            if ($show) {
                $available[] = [$label, $command];
            }
        }
        return $this->decorateScreen($screen, $available);
    }

    private function decorateScreen(string $screen, array $available): array
    {
        $settings = $this->screenSettings($screen);
        foreach ($settings['entries'] as &$entry) {
            if (isset($entry['label'])) { $entry['label'] = $this->screenText($entry['label']); }
        }
        unset($entry);
        return CM_FIDO_Terminal_Screens::menu($screen, $available, $settings);
    }

    private function screenShortcut(string $screen, string $key): ?string
    {
        if (strlen($key) !== 1 || !ctype_alpha($key) || !$this->hasCustomScreen($screen)) {
            return null;
        }
        foreach ($this->screenEntries($screen) as [, $command, $shortcut]) {
            if ($shortcut === $key) {
                return $command;
            }
        }
        return null;
    }

    private function activateScreenEntry(string $command): void
    {
        if ($this->treeVisible && preg_match('/^TREE ([0-9]+)$/D', $command, $m)) {
            $this->selectCustomEntry((int) $m[1]);
            return;
        }
        if ($this->filesMenu && CM_FIDO_Terminal_Screens::usage($command) !== $command) {
            $this->leaveScreenArtwork();
            $this->menu = [];
            $this->printLine('Use ' . CM_FIDO_Terminal_Screens::usage($command) . '.');
            $this->prompt();
            return;
        }
        $this->dispatch($command);
    }

    private function treeCaller(): array
    {
        $signed = $this->userId > 0 || $this->packetId > 0;
        $approved = $signed && !$this->pendingCaller;
        $verified = $approved && class_exists('CM_FIDO_Terminal_Callers')
            && CM_FIDO_Terminal_Callers::verified($this->userId, $this->packetId);
        return ['ids' => array_filter([$this->userId > 0 ? 'wp:' . $this->userId : '',
            $this->packetId > 0 ? 'packet:' . $this->packetId : '']),
            'transport' => in_array($this->displayTransport, ['telnet', 'ssh', 'web'], true) ? $this->displayTransport : 'rf',
            'guest' => !$signed, 'pending' => $this->pendingCaller, 'approved' => $approved,
            'verified' => $verified, 'sysop' => $approved && CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)];
    }

    private function treeRoot(): string
    {
        $config = $this->navigationTree();
        return $config['enabled'] ? CM_FIDO_Menu_Trees::root($config, $this->treeCaller()) : '';
    }

    private function currentTreeEntries(): ?array
    {
        $config = $this->navigationTree();
        if (!$config['enabled']) { $this->treePath = []; return null; }
        $caller = $this->treeCaller();
        $root = CM_FIDO_Menu_Trees::root($config, $caller);
        if ($root === '') { $this->treePath = []; return null; }
        if (($this->treePath[0] ?? '') !== $root) { $this->treePath = [$root]; }
        // Revalidate every parent link after a profile or configuration change.
        for ($i = 1; $i < count($this->treePath); $i++) {
            $valid = false;
            foreach ($config['menus'][$this->treePath[$i - 1]]['entries'] ?? [] as $entry) {
                if ($entry['type'] === 'menu' && $entry['target'] === $this->treePath[$i]
                    && CM_FIDO_Menu_Trees::allowed($entry['access'], $caller)) { $valid = true; break; }
            }
            if (!$valid) { $this->treePath = array_slice($this->treePath, 0, $i); break; }
        }
        $this->activeTreeTitle = $config['menus'][end($this->treePath)]['title'] ?? 'Custom menu';
        $entries = [];
        if ($this->builtInGuide && end($this->treePath) === 'networks' && $caller['approved']) {
            foreach (CM_FIDO_EchoMail::visibleZones($this->userId) as $zone) {
                $entries[] = ['label'=>CM_FIDO_Menu_Standard::label($zone), 'type'=>'command',
                    'target'=>'AREAS ZONE '.$zone, 'context'=>'fido', 'access'=>'approved', 'key'=>'', 'help'=>''];
            }
        }
        foreach ($config['menus'][end($this->treePath)]['entries'] ?? [] as $entry) {
            if (!CM_FIDO_Menu_Trees::allowed($entry['access'], $caller)) { continue; }
            if ($this->builtInGuide && $entry['type']==='menu') {
                if ($entry['target']==='files' && !$this->fileCaller()) continue;
                if ($entry['target']==='chat' && (!CM_FIDO_Packet_Chat::enabled() || !$this->serviceEnabled('chat'))) continue;
            }
            if ($entry['type'] === 'door' && !isset($this->availableDoors()[$entry['target']])) { continue; }
            if ($entry['type'] === 'command') {
                $word = strtoupper(explode(' ', $entry['target'], 2)[0]);
                $context = $entry['context'] ?? 'node';
                if ($this->builtInGuide && $word === 'PASSWD' && (!$this->terminalCaller || $this->packet
                    || empty(CM_FIDO_BPQ_Import::identity_by_id($this->packetId)->caller_login))) continue;
                if (($context === 'doors' && !$this->canUseDoors()) || ($context === 'files' && !$this->fileCaller())) { continue; }
                if (($word === 'DOORS' && !$this->canUseDoors()) || ($word === 'FILES' && !$this->fileCaller())
                    || ($word === 'SYSOP' && !$caller['sysop']) || (in_array($word, ['MAIL','NEWMAIL','SETTINGS'], true) && !$caller['approved'])
                    || ($context === 'node' && $this->pendingCaller && !in_array($word, ['?', 'HELP', 'FIDO', 'BBS', 'INFO', 'PORTS', 'VERSION', 'STATUS', 'BYE', 'MENU'], true))) { continue; }
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    private function showCustomMenu(bool $clear): bool
    {
        $entries = $this->currentTreeEntries();
        if ($entries === null) { $this->treeVisible = false; $this->treeEntries = []; return false; }
        $this->treeVisible = true;
        $this->treeEntries = $entries;
        $this->menu = []; $this->menuIndex = 0;
        $this->areaCounts = false; $this->areaMenuTitle = ''; $this->displayLines = [];
        if ($this->builtInGuide && count($this->treePath) > 1) {
            $this->menu[] = ['Back to previous menu', 'TREE 0'];
        }
        foreach ($entries as $n => $entry) {
            $this->menu[] = [$this->screenText($entry['label']), 'TREE ' . ($n + 1), $entry['key']];
        }
        if (!$this->builtInGuide) {
            $this->menu[] = ['Back / return to root', 'TREE 0'];
        }
        if ($this->menuEnabled()) { $this->drawMenu($clear); }
        else {
            $this->printLine($this->screenText($this->menuLocation()));
            $settings = CM_FIDO_Terminal_Screens::settings('tree-' . end($this->treePath));
            if ($settings['enabled'] && $settings['text'] !== '') { $this->printLine($this->screenText($settings['text'])); }
            foreach ($this->menu as $n => $entry) {
                $number = $this->builtInGuide && count($this->treePath) > 1 ? $n : $n + 1;
                $this->printLine($number . '  ' . $entry[0] . (!empty($entry[2]) ? ' [' . $entry[2] . ']' : ''));
            }
            $this->printLine('Select a number or shortcut; BACK, MENU ROOT, HELP MENU, MENU OFF.');
        }
        return true;
    }

    private function selectCustomEntry(int $number): void
    {
        if ($this->terminalCaller && !$this->refreshCallerAccess()) { return; }
        // An old numbered display must not select a different entry after edits.
        $previousPath = $this->treePath;
        $entries = $this->currentTreeEntries();
        if ($entries === null || $previousPath !== $this->treePath || $entries !== $this->treeEntries) {
            $this->menu = []; $this->treeVisible = false;
            $this->printLine('Menu changed. Select again.');
            $this->showCustomMenu(true); $this->prompt(); return;
        }
        if ($number === 0 || $number === count($entries) + 1) {
            if (count($this->treePath) > 1) { array_pop($this->treePath); }
            $this->showCustomMenu(true); $this->prompt(); return;
        }
        $entry = $entries[$number - 1] ?? null;
        if (!$entry) { $this->printLine('Unknown menu selection.'); $this->prompt(); return; }
        if ($entry['type'] === 'menu') {
            $this->treePath[] = $entry['target'];
            $this->showCustomMenu(true); $this->prompt(); return;
        }
        $this->leaveScreenArtwork(); $this->treeVisible = false; $this->menu = [];
        if ($entry['type'] === 'door') {
            $this->doorsMenu = true;
            $this->launchDoor($entry['target']);
            return;
        }
        if (strtoupper($entry['target']) === 'MENU OFF') {
            $this->chooseMenus(false);
            $this->printLine('Menu mode off. Enter MENU to turn it back on.'); $this->prompt(); return;
        }
        $this->treeAction = true;
        try {
            $context = $entry['context'] ?? 'node';
            if ($context !== 'node') {
                $this->dispatch(['packet' => 'BBS', 'fido' => 'FIDO', 'files' => 'FILES', 'doors' => 'DOORS'][$context]);
                $entered = match ($context) {
                    'packet' => $this->mail, 'fido' => $this->fido,
                    'files' => $this->filesMenu, 'doors' => $this->doorsMenu,
                    default => false,
                };
                // Never feed a configured command into authentication or a draft.
                if (!$entered || $this->closing || $this->loginStage !== '' || $this->draft !== null
                    || $this->door !== null || $this->js8Console !== null || is_resource($this->remote)) { return; }
                $this->menu = []; $this->displayLines = []; $this->areaMenuTitle = ''; $this->areaCounts = false;
            }
            $this->dispatch($entry['target']);
        } finally { $this->treeAction = false; }
    }

    private function customMenuInput(string $command, string $argument): bool
    {
        if ($command === 'MENU' && in_array(strtoupper($argument), ['', 'ROOT'], true) && $this->treeRoot() !== '') {
            $this->chooseMenus(true);
            if (strtoupper($argument) === 'ROOT') { $this->treePath = []; }
            $this->showCustomMenu(true); $this->prompt(); return true;
        }
        if (!$this->treeVisible) { return false; }
        if ($command === 'MENU' && strtoupper($argument) === 'OFF') {
            $this->leaveScreenArtwork(); $this->treeVisible = false; $this->menu = []; $this->chooseMenus(false);
            $this->printLine('Menu mode off. Enter MENU to turn it back on.'); $this->prompt(); return true;
        }
        if ($command === 'HELP' && strtoupper($argument) === 'MENU') {
            $this->menu = [];
            $this->leaveScreenArtwork();
            $entries = $this->currentTreeEntries() ?? [];
            if ($this->builtInGuide && count($this->treePath) > 1) $this->printLine('0 Back - Return to the previous menu');
            foreach ($entries as $i => $entry) {
                $hint = $entry['help'] ?: ($entry['type'] === 'menu' ? 'Open submenu' : $entry['target']);
                $this->printLine(($i + 1) . ' ' . $entry['label'] . ' - ' . $hint);
            }
            $this->prompt(); return true;
        }
        if ($argument === '' && $command === 'BACK') { $this->selectCustomEntry(0); return true; }
        if ($argument === '' && ctype_digit($command)) { $this->selectCustomEntry((int) $command); return true; }
        if ($argument === '' && strlen($command) === 1) {
            foreach ($this->treeEntries as $i => $entry) {
                if ($entry['key'] === $command) { $this->selectCustomEntry($i + 1); return true; }
            }
        }
        return false;
    }

    private function showNodeScreen(): void
    {
        if ($this->menuMode && $this->showCustomMenu(true)) { return; }
        if ($this->menuEnabled()) {
            $this->openMenu(true);
        } else {
            $this->showTextScreen('node', $this->screenSettings('node'));
        }
    }

    private function showFilesScreen(): void
    {
        $settings = $this->screenSettings('files');
        if ($this->interactiveGuide() && $this->fileListOpen) {
            $this->showFiles();
        } elseif ($this->interactiveGuide() && !$settings['custom']) {
            $this->showFileAreas();
        } elseif (!$settings['custom'] && !$this->graphicalScreen('files')) {
            $this->showFileAreas();
            $this->printFileHelp();
        } elseif ($this->menuEnabled()) {
            $this->menu = $this->screenEntries('files');
            $this->menuIndex = 0;
            $this->drawMenu(true);
        } else {
            $this->showTextScreen('files', $settings);
        }
    }

    private function showTextScreen(string $screen, array $settings): void
    {
        $this->printLine($this->screenText($settings['title']));
        if ($settings['text'] !== '') {
            $this->printLine($this->screenText($settings['text']));
        }
        foreach ($this->screenEntries($screen) as [$label, $command, $key]) {
            $this->printLine(($key !== '' ? $key . '  ' : '') . $label . ' (' . CM_FIDO_Terminal_Screens::usage($command) . ')');
        }
    }

    private function drawArtworkMenu(array $settings): bool
    {
        if (!$this->menuEnabled() || !CM_FIDO_Terminal_Screens::enabled() || $settings['artwork'] === '' || $this->columns < 80 || $this->rows < 25) {
            return false;
        }
        $raw = base64_decode($settings['artwork'], true);
        $art = is_string($raw) ? CM_FIDO_Telnet_Login_Screen::artwork($raw) : null;
        if ($art === null) {
            return false;
        }
        $screen = $this->screenContext();
        $title = $settings['custom'] ? $this->screenText($settings['title']) : ($screen === 'files' ? 'Files' : $this->menuLocation());
        if ($this->treeVisible && $this->builtInGuide && !empty($settings['bundled'])) {
            $art = str_replace(['Location','{QTH:21}','DISPLAY TEXT: native text  |  MENU: redraw'],
                ['Last call (UTC)','{LAST_CALL:21}','BACK  |  MAIN  |  HELP MENU  |  BBS  |  MENU OFF'], $art);
            if ($this->guideTheme !== 'classic') {
                $art = str_replace(["\x1b[1;34m","\x1b[1;36m","\x1b[1;33m"], $this->terminalColor('menu'), $art);
            }
        }
        $art = CM_FIDO_Terminal_Screens::substitute($art, ['SCREEN_TITLE' => $title] + $this->screenValues());
        $art = $this->effectiveDisplay() === 'CP437' ? $art : self::convertDisplayText($art, 'CP437', 'UTF-8');
        if ($this->telnet) {
            $art = str_replace("\xff", "\xff\xff", $art);
        }
        $layout = $settings['layout'];
        $lines = $layout['lines'];
        $start = intdiv($this->menuIndex, $lines) * $lines;
        $this->output .= "\x1b[2J\x1b[H" . str_replace("\n", "\r\n", $art) . "\x1b[0m";
        for ($offset = 0; $offset <= $lines; ++$offset) {
            $index = $start + $offset;
            $entry = $this->menu[$index] ?? null;
            $label = '';
            $color = $this->terminalColor('menu');
            if ($offset === $lines) {
                $label = $this->menuBackAvailable() ? 'Left/Esc: Back | Arrows + Enter | Command'
                    : (!empty($settings['bundled']) ? 'Arrows + Enter | Number + Enter | Command'
                        : $this->screenText($settings['title']) . ' | Arrows + Enter or type a command.');
                $color = $this->terminalColor('navigation');
            } elseif ($entry) {
                $number = $this->builtInGuide && count($this->treePath) > 1 ? $index : $index + 1;
                $label = ($this->areaMenuTitle === '' ? $number . ' ' : '  ') . $entry[0];
                if ($this->areaCounts && array_key_exists(3, $entry)) {
                    $suffix = '  Unread ' . ($entry[2] ?? '-') . ' / Total ' . $entry[3];
                    $label = $this->displayLabel($label, max(0, $layout['width'] - strlen($suffix))) . $suffix;
                } elseif (!$this->areaCounts && !empty($entry[2])) {
                    $label .= ' [' . $entry[2] . ']';
                }
                $color = $index === $this->menuIndex ? $this->terminalSelection() : $color;
            }
            $this->output .= sprintf("\x1b[%d;%dH", $layout['row'] + $offset, $layout['column'])
                . str_repeat(' ', $layout['width'])
                . sprintf("\x1b[%d;%dH", $layout['row'] + $offset, $layout['column'])
                . $color . $this->encodeDisplay($this->displayLabel($label, $layout['width'])) . "\x1b[0m";
        }
        $this->screenArtworkActive = true;
        return true;
    }

    private function leaveScreenArtwork(): void
    {
        if ($this->screenArtworkActive) {
            $this->screenArtworkActive = false;
            $this->output .= "\x1b[0m\x1b[2J\x1b[H";
        }
    }

    private function openMenu(bool $clear): void
    {
        $this->areaCounts = false;
        if (!$this->fido && !$this->mail) {
            if (!$this->filesMenu && !$this->doorsMenu && $this->menuMode && $this->showCustomMenu($clear)) { return; }
            $this->menu = $this->screenEntries('node');
            $this->menuIndex = 0;
            $this->drawMenu($clear);
            return;
        }
        $this->menu = $this->fido
            ? [[($this->fidoArea === '' ? 'List NetMail' : 'List Echomail'), 'L'], ['Echomail areas', 'AREAS'], ['Return to node', 'NODE'], ['Select NetMail', 'NETMAIL']]
            : [[($this->bulletinArea === '' ? 'List personal mail' : 'List bulletins'), 'L'], ['Bulletin areas', 'AREAS'], ['Select personal mail', 'AREA -'], ['Return to node', 'NODE'], ['Help', '?']];
        if ($this->userId > 0 || $this->packetId > 0) {
            $this->menu[] = ['New Mail', 'NEWMAIL'];
            $this->menu[] = ['Caller Settings', 'SETTINGS'];
        }
        if ($this->fileCaller()) {
            $this->menu[] = ['Files', 'FILES'];
        }
        if (($this->mail || $this->fido) && !$this->packet && !$this->bpqTerm && ($this->userId > 0 || $this->packetId > 0)) {
            $this->menu[] = ['Offline mail (QWK/REP)', 'QWK'];
        }
        if (CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
            $this->menu[] = ['Sysop', 'SYSOP MENU'];
        }
        $this->menu[] = ['Text commands', 'MENU OFF'];
        if ($this->userId > 0 || $this->packetId > 0) {
            $this->menu[] = ['Inbox and Sent Mail', 'MAIL'];
        }
        $screen = $this->screenContext();
        if ($screen !== null && $this->hasCustomScreen($screen)) {
            $this->menu = $this->decorateScreen($screen, $this->menu);
        }
        $this->menuIndex = 0;
        $this->drawMenu($clear);
    }

    private function sysopMenu(bool $open): void
    {
        if (!CM_FIDO_Packet_Terminal_Data::isSysop($this->userId)) {
            $this->printLine('Sysop access required.');
            return;
        }
        if ($open && $this->menuEnabled()) {
            $choices = match (true) {
                $this->fido => [['Queue status', 'QUEUE'], ['Read-only local netmail', 'ALL'], ['Mailbox commands', 'SYSOP HELP']],
                $this->mail => [['Forwarding queue', 'FWD QUEUE'], ['RMS poll flags', 'SHOWRMSPOLL'], ['Packet BBS commands', 'SYSOP HELP']],
                default => [['Port 1 action status', 'SYSOP STATUS'], ['Node maintenance commands', 'SYSOP HELP']],
            };
            $choices[] = ['Worker status', 'SYSOP WORKERS'];
            $screen = $this->fido ? 'fido_sysop' : ($this->mail ? 'packet_sysop' : 'node_sysop');
            if ($this->hasCustomScreen($screen)) {
                $choices = $this->decorateScreen($screen, $choices);
            }
            $this->openAreaMenu($this->menuLocation() . ' > Sysop', $choices, false, false, false, $screen);
            return;
        }
        $help = match (true) {
            $this->fido => "QUEUE [MORE] - Queued and undelivered mail\nALL - Read all local netmail\nMB login, #id, or @call - Read another mailbox",
            $this->mail => CM_FIDO_Packet_Terminal_Data::sysopHelp()
                . "\nST postal-code@NTS-route, LT, LD, RT n, DT n (accept delivery), D n (mark delivered)",
            default => CM_FIDO_Packet_Sysop::node($this->userId, 'SYSOP', '', $this->station) ?? '',
        };
        $this->printLine($this->mail ? $help : $help . "\nSYSOP WORKERS - Worker, timer, and host status");
    }

    private function openAreaMenu(string $title, array $choices, bool $more, bool $hasNext, bool $counts = false, string $screen = ''): void
    {
        $this->areaScreen = $screen;
        $this->areaMenuTitle = $title;
        $this->areaCounts = $counts;
        $this->menu = array_merge([['Back to previous menu', 'MENU']], $choices);
        if ($more) {
            $this->menu[] = ['First page of areas', $this->fido && $this->echoZone >= 0 ? 'AREAS ZONE '.$this->echoZone : 'AREAS'];
        }
        if ($hasNext) {
            $this->menu[] = ['Next page of areas', 'AREAS MORE'];
        }
        $this->menu[] = ['Text commands', 'MENU OFF'];
        $this->menuIndex = $choices === [] ? 0 : 1;
        $this->drawMenu(true);
        if ($choices === []) {
            $this->terminalColoredLine('information', 'No areas to display.');
        }
    }

    private function menuLocation(): string
    {
        if ($this->treeVisible && $this->treePath && !$this->mail && !$this->fido && !$this->filesMenu && !$this->doorsMenu) {
            return $this->activeTreeTitle;
        }
        if ($this->areaMenuTitle !== '') {
            return $this->areaMenuTitle;
        }
        if ($this->doorsMenu) {
            return 'Node > Doors';
        }
        $location = $this->fido ? 'FidoNet' : ($this->mail ? 'Packet BBS' : 'Node');
        if ($this->fido) {
            $area = $this->fidoArea !== '' ? $this->fidoArea
                : ($this->netmailAuditMailbox === null ? 'NetMail' : 'NetMail Audit');
        } else {
            $area = $this->mail ? ($this->bulletinArea ?: 'Personal Mail') : '';
        }
        return $location . ($area === '' ? '' : ' > ' . $area);
    }

    private function terminalColor(string $role): string
    {
        return "\x1b[" . $this->terminalColors[$role] . 'm';
    }

    private function terminalSelection(): string
    {
        return $this->terminalColors['highlight'] === 39
            ? "\x1b[7m" : $this->terminalColor('highlight') . "\x1b[4m";
    }

    private function terminalColoredLine(string $role, string $text): void
    {
        $this->output .= $this->terminalColor($role);
        $this->printLine($text);
        $this->output .= "\x1b[0m";
    }

    private function monitorSuspended(): bool
    {
        return $this->door !== null || $this->download !== null || $this->winlinkGateway !== null
            || is_resource($this->remote) || $this->loginStage !== '';
    }

    private function splitMonitor(): bool
    {
        return $this->js8Console === null && $this->textMonitorPorts !== [] && $this->ansiDisplay() && !$this->closing && !$this->monitorSuspended();
    }

    private function suspendMonitorPane(): void
    {
        if ($this->monitorPaneTop !== 0) {
            $this->output .= "\x1b[r\x1b[2J\x1b[H";
            $this->monitorPaneTop = 0;
        }
    }

    private function resumeMonitorPane(): void
    {
        if ($this->monitorPaneTop === 0 && $this->splitMonitor()) {
            $this->clearCallerDisplay();
        }
    }

    private function stopTextMonitor(): void
    {
        $this->suspendMonitorPane();
        $this->textMonitorPorts = $this->traceCursors = $this->monitorLines = [];
        $this->linkTrace = null;
    }

    private function callerRows(): int
    {
        return $this->splitMonitor() ? min($this->rows - 2, max(6, intdiv($this->rows, 2))) : $this->rows;
    }

    private function clearCallerDisplay(): void
    {
        $this->output .= "\x1b[2J\x1b[H";
        if (!$this->splitMonitor()) {
            return;
        }
        $topRows = $this->callerRows();
        $this->monitorPaneTop = $topRows + 2;
        // Local output scrolls only the upper pane. The lower pane is painted by absolute cursor address.
        $this->output .= sprintf("\x1b[?6l\x1b[1;%dr\x1b[%d;1H", $topRows, $topRows + 1);
        $label = '--- MON ' . implode(' ', $this->textMonitorPorts) . ' (UTC) | MON OFF ---';
        $this->output .= $this->terminalColor('navigation')
            . $this->encodeDisplay($this->displayLabel(str_pad($label, $this->columns - 2, '-'))) . "\x1b[0m";
        $this->drawMonitorLines();
        $this->output .= "\x1b[H";
    }

    private function redrawMonitorView(): void
    {
        if ($this->reader !== null) {
            $this->drawReader();
        } elseif ($this->displayLines !== []) {
            $this->drawMailPage(false);
        } elseif ($this->menuEnabled() && $this->menu !== []) {
            $this->drawMenu(true);
        } else {
            $this->clearCallerDisplay();
        }
    }

    private function drawMonitorLines(): void
    {
        $height = $this->rows - $this->monitorPaneTop + 1;
        $lines = array_slice($this->monitorLines, -$height);
        $this->output .= "\x1b7";
        for ($i = 0; $i < $height; ++$i) {
            $this->output .= sprintf("\x1b[%d;1H\x1b[2K", $this->monitorPaneTop + $i);
            if (isset($lines[$i])) {
                [$text, $port] = $lines[$i];
                $this->output .= "\x1b[" . $this->monitorColor($port) . 'm'
                    . $this->encodeDisplay($this->displayLabel($text)) . "\x1b[0m";
            }
        }
        $this->output .= "\x1b8";
    }

    private function drawMenu(bool $clear): void
    {
        $split = $this->splitMonitor();
        $clear = $clear || $split;
        $screen = $this->screenContext();
        $settings = $screen !== null ? $this->screenSettings($screen) : null;
        if (!$split && $clear && $settings && $this->drawArtworkMenu($settings)) {
            return;
        }
        $this->screenArtworkActive = false;
        $location = $settings && $settings['custom'] ? $this->screenText($settings['title']) : ($screen === 'files' ? 'Files' : $this->menuLocation());
        if ($clear) {
            $this->displayHeading($location . ' | ' . $this->screenText('{BBS_NAME}'));
        } else {
            $this->terminalColoredLine('information', $this->displayLabel($location));
        }

        if ($this->areaCounts && $this->columns >= 52) {
            $this->terminalColoredLine('information', '  ' . $this->areaColumns('Area', 'Unread', 'Total'));
        }
        $pageSize = $this->menuPageSize();
        $start = intdiv($this->menuIndex, $pageSize) * $pageSize;
        foreach (array_slice($this->menu, $start, $pageSize, true) as $index => $entry) {
            $this->output .= $index === $this->menuIndex ? $this->terminalSelection() : $this->terminalColor('menu');
            $number = $this->builtInGuide && count($this->treePath) > 1 ? $index : $index + 1;
            $prefix = $this->areaMenuTitle === '' ? $number . ' ' : '  ';
            $label = $entry[0];
            if ($settings && !$this->areaCounts && !empty($entry[2])) {
                $label .= ' [' . $entry[2] . ']';
            }
            if ($this->areaCounts && array_key_exists(3, $entry)) {
                $label = $this->areaColumns($label, $entry[2] === null ? '-' : (string) $entry[2], (string) $entry[3]);
            }
            $this->printLine($this->displayLabel($prefix . $label));
            $this->output .= "\x1b[0m";
        }
        $this->terminalColoredLine('navigation', $this->areaMenuTitle === ''
            ? ($this->menuBackAvailable() ? 'Left/Esc: Back | Arrows + Enter, number, or command.' : 'Arrows + Enter, number, or type a command.')
            : 'Left/Esc: Back | Arrows / Page Up / Page Down + Enter.');
    }

    private function areaColumns(string $label, string $unread, string $total): string
    {
        $width = $this->columns - 4;
        if ($this->columns < 52) {
            $side = (int) $unread > 0 ? '[Unread]' : '';
            $nameWidth = $width - 9;
            return str_pad(substr($label, 0, $nameWidth), $nameWidth) . ' ' . $side;
        }
        $countWidth = 10;
        $nameWidth = $width - 2 * ($countWidth + 1);
        return str_pad(substr($label, 0, $nameWidth), $nameWidth)
            . sprintf(' %10s %10s', $unread, $total);
    }

    private function menuPageSize(): int
    {
        if (!$this->splitMonitor() && $this->screenArtworkActive && ($screen = $this->screenContext()) !== null) {
            return $this->screenSettings($screen)['layout']['lines'];
        }
        return $this->callerRows() - ($this->callerRows() >= 12 ? 7 : 4) - ($this->areaCounts && $this->columns >= 52 ? 1 : 0);
    }

    private function displayLabel(string $text, ?int $width = null): string
    {
        preg_match_all('/\X/u', self::cleanOutput(str_replace(["\r", "\n", "\t"], ' ', $text)), $characters);
        return implode('', array_slice($characters[0] ?? [], 0, $width ?? ($this->columns - 2)));
    }

    private function displayHeading(string $title): void
    {
        $line = str_repeat('─', min(78, $this->columns - 2));
        $this->clearCallerDisplay();
        $this->output .= $this->terminalColor('information');
        if ($this->callerRows() >= 12) {
            $this->printLine($line);
        }
        $this->printLine($this->displayLabel($title));
        if ($this->callerRows() >= 12) {
            $this->printLine($line);
        }
        $this->output .= "\x1b[0m";
    }

    private function printMailResult(string $command, string|array $result): void
    {
        $this->displayUnverified = is_array($result) && !empty($result['unverified']);
        if (is_array($result)) {
            $body = (string) $result['body'];
            $rendered = CM_FIDO_ANSI::render($body, $result['ansi_source'] ?? null);
            $hint = $result['hint'] ?? '';
            $limit = $command === 'MAIL' ? 48000 : 16000;
            if (!empty($rendered['lines']) && $this->ansiDisplay()) {
                $lines = $this->wrapMailLines($result['heading']);
                array_push($lines, ...$this->wrapAnsiLines($rendered['lines'], $limit));
                if ($hint !== '') {
                    array_push($lines, ...$this->wrapMailLines(substr($hint, 1)));
                }
                $this->showMailLines($lines);
                return;
            }
            $body = $rendered['plain'] ?? $body;
            if (strlen($body) > $limit && ($command !== 'MAIL' || $rendered !== null)) {
                $body = wp_check_invalid_utf8(substr($body, 0, $limit), true) . "\n[Message shortened for the terminal]";
            }
            $result = $result['heading'] . "\n" . $body . $hint;
            if (!$this->ansiDisplay()) {
                if ($this->displayUnverified) {
                    $this->printLine($this->verificationWarning());
                }
                if ($rendered === null) {
                    $this->printLine($result);
                } else {
                    $this->printMailLines($this->wrapMailLines($result, $this->columns));
                }
                return;
            }
        }
        if (!$this->ansiDisplay() || !in_array($command, ['AREAS', 'L', 'LR', 'LL', 'LM', 'LP', 'LMP', 'LB', 'R', 'RP', 'WORKERS', 'MAIL'], true)) {
            $this->printLine($result);
            return;
        }
        $this->showMailLines($this->wrapMailLines($result));
    }

    private function wrapMailLines(string $result, ?int $width = null): array
    {
        $width ??= $this->columns - 1;
        $lines = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $result)) as $line) {
            $line = str_replace("\t", '    ', self::cleanOutput($line));
            if (!preg_match_all('/\X/u', $line, $matches)) {
                $lines[] = $line;
                continue;
            }
            $part = '';
            $used = 0;
            foreach ($matches[0] as $character) {
                $cells = function_exists('mb_strwidth') ? max(1, mb_strwidth($character, 'UTF-8')) : 1;
                if ($used + $cells > $width) {
                    $lines[] = $part;
                    $used = 0;
                    $part = '';
                }
                $part .= $character;
                $used += $cells;
            }
            $lines[] = $part;
        }
        return $lines;
    }

    private function showMailLines(array $lines): void
    {
        if (count($lines) <= $this->mailPageSize()) {
            if ($this->displayUnverified) {
                $this->printLine($this->verificationWarning());
            }
            $this->printMailLines($lines);
            return;
        }
        $this->displayLines = $lines;
        $this->displayOffset = 0;
        $this->drawMailPage(false);
    }

    private function mailPageSize(): int
    {
        return max(1, $this->callerRows() - 4 - (int) $this->displayUnverified);
    }

    private function drawMailPage(bool $prompt = true): void
    {
        $this->clearCallerDisplay();
        $pageSize = $this->mailPageSize();
        if ($this->displayUnverified) {
            $this->printLine($this->verificationWarning());
        }
        $this->printMailLines(array_slice($this->displayLines, $this->displayOffset, $pageSize));
        $range = sprintf('Lines %d-%d of %d', $this->displayOffset + 1,
            min(count($this->displayLines), $this->displayOffset + $pageSize), count($this->displayLines));
        $this->printLine($this->columns > strlen($range) + 18 ? $range . '. Up/Down to page.' : $this->displayLabel($range));
        if (!$this->guideForm && $this->menuEnabled()) {
            $this->printLine('Press Enter to return to the menu.');
        }
        if ($prompt) {
            $this->prompt();
        }
    }

    private static function convertDisplayText(string $text, string $from, string $to): string
    {
        // IBM PC high characters. Plain C0 controls retain their transport meaning.
        static $map = null;
        if ($map === null) {
            $characters = 'ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»'
                . '░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀'
                . 'αßΓπΣσµτΦΘΩδ∞φε∩≡±≥≤⌠⌡÷≈°∙·√ⁿ²■ ';
            $map = array_combine(array_map('chr', range(128, 255)), preg_split('//u', $characters, -1, PREG_SPLIT_NO_EMPTY));
        }
        if ($from === 'CP437') {
            return strtr($text, $map);
        }
        $reverse = $to === 'CP437' ? array_flip($map) : [];
        return (string) preg_replace_callback('/[^\x00-\x7f]/u',
            static fn(array $match): string => $reverse[$match[0]] ?? '?', $text);
    }

    private function encodeDisplay(string $text): string
    {
        if ($this->displayTransport === '') {
            return $text;
        }
        $mode = $this->effectiveDisplay();
        if (!preg_match('//u', $text)) {
            $text = self::convertDisplayText($text, 'CP437', 'UTF-8');
        }
        if ($mode !== 'UTF8') {
            $text = self::convertDisplayText($text, 'UTF-8', $mode);
        }
        return $this->telnet ? str_replace("\xff", "\xff\xff", $text) : $text;
    }

    private function printInfo(): void
    {
        $text = $this->station['info'] !== '' ? $this->station['info'] : $this->station['node'];
        if ($this->menuEnabled()) {
            $this->terminalColoredLine('information', $text);
        } else {
            $this->printLine($text);
        }
    }

    private function printLine(string $text, bool $encode = true): void
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = $this->bpqTerm ? str_replace(["\xFE", "\xFF"], '', $text) : $text;
        $text = self::cleanOutput($text);
        $end = $this->telnet ? "\r\n" : (($this->packet || $this->bpqTerm) ? "\r" : "\n");
        $this->output .= str_replace("\n", $end, $encode ? $this->encodeDisplay($text) : $text) . $end;
    }

    private function prompt(): void
    {
        if ($this->loginStage==='security') return;
        if ($this->guideForm) {
            $this->output .= $this->encodeDisplay($this->guideForm['prompt'].'> ');
            return;
        }
        if ($this->js8Console !== null) {
            if ($this->ansiDisplay()) {
                $this->drawJs8Console();
            } else {
                $this->output .= 'JS8 ' . $this->js8Console['port'] . '> ';
            }
            return;
        }
        $this->resumeMonitorPane();
        if ($this->screenArtworkActive && ($screen = $this->screenContext()) !== null) {
            $layout = $this->screenSettings($screen)['layout'];
            $this->output .= sprintf("\x1b[%d;%dH", $layout['prompt_row'], $layout['prompt_column']);
        }
        if ($this->doorsMenu) {
            $this->output .= 'DOORS> ';
            return;
        }
        if ($this->filesMenu) {
            $this->output .= 'FILES> ';
            return;
        }
        if ($this->chatSession !== '') {
            if ($this->ansiChat()) {
                $this->redrawChatInput();
            } else {
                $this->output .= 'CHAT> ';
            }
            return;
        }
        if ($this->automaticMenuEnabled() && $this->menu === [] && $this->displayLines === []
            && $this->loginStage === '' && $this->draft === null
            && !$this->closing && !is_resource($this->remote)) {
            $this->openMenu(false);
            if ($this->screenArtworkActive && ($screen = $this->screenContext()) !== null) {
                $layout = $this->screenSettings($screen)['layout'];
                $this->output .= sprintf("\x1b[%d;%dH", $layout['prompt_row'], $layout['prompt_column']);
            }
        }
        $text = $this->fido ? 'FIDO> ' : ($this->mail ? 'de ' . $this->station['bbs'] . '> ' : $this->station['node'] . '} ');
        $this->output .= $this->encodeDisplay($text);
    }
}
