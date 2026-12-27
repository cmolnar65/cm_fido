<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

final class CM_FIDO_Browser_Help
{
    public static function init(): void
    {
        add_action('init', [self::class, 'routes'], 1);
        add_filter('query_vars', [self::class, 'queryVars']);
        add_action('template_redirect', [self::class, 'dispatch'], 5);
    }

    public static function routes(): void
    {
        CM_FIDO_BBS_URL::addRule('/help/?$', 'index.php?cm_fido_route=bbs-help');
        CM_FIDO_BBS_URL::addRule('/help/([a-z0-9-]+)/?$', 'index.php?cm_fido_route=bbs-help&cm_fido_help_topic=$matches[1]');
    }

    public static function queryVars(array $vars): array
    {
        $vars[] = 'cm_fido_help_topic';
        return $vars;
    }

    public static function dispatch(): void
    {
        if (get_query_var('cm_fido_route') !== 'bbs-help') {
            return;
        }
        $topic = get_query_var('cm_fido_help_topic', '');
        $topics = self::topics();
        status_header(is_string($topic) && ($topic === '' || isset($topics[$topic])) ? 200 : 404);
        CM_FIDO_Page_Layout::header();
        self::render(is_string($topic) ? $topic : '-');
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    public static function render(string $topic): void
    {
        $topics = self::topics();
        $entry = $topics[$topic] ?? null;
        echo '<main class="cm-fido-packet-home"><div class="cm-fido-packet-content">';
        echo '<nav aria-label="' . esc_attr__('Help navigation', 'anything-goes-bbs') . '"><p>';
        self::link('', __('BBS home', 'anything-goes-bbs'));
        if ($topic !== '') {
            echo ' / ';
            self::link('help/', __('Help index', 'anything-goes-bbs'));
        }
        echo '</p></nav>';

        if ($topic === '') {
            echo '<h1>' . esc_html__('BBS User Manual', 'anything-goes-bbs') . '</h1><dl>';
            foreach ($topics as $slug => $item) {
                echo '<dt>';
                self::link('help/' . $slug . '/', $item['title']);
                echo '</dt><dd>' . esc_html($item['summary']) . '</dd>';
            }
            echo '</dl>';
        } elseif ($entry === null) {
            echo '<h1>' . esc_html__('Help topic not found', 'anything-goes-bbs') . '</h1>';
        } else {
            echo '<article><h1>' . esc_html($entry['title']) . '</h1><p>' . esc_html($entry['summary']) . '</p>';
            echo '<h2>' . esc_html__('Browser', 'anything-goes-bbs') . '</h2>';
            foreach ($entry['browser'] as $step) {
                echo '<p>' . esc_html($step) . '</p>';
            }
            if (!empty($entry['links'])) {
                echo '<ul>';
                foreach ($entry['links'] as $path => $label) {
                    echo '<li>';
                    self::link($path, $label);
                    echo '</li>';
                }
                echo '</ul>';
            }
            if (!empty($entry['commands'])) {
                echo '<h2>' . esc_html__('Terminal commands', 'anything-goes-bbs') . '</h2><dl>';
                foreach ($entry['commands'] as $command => $description) {
                    echo '<dt><code>' . esc_html($command) . '</code></dt><dd>' . esc_html($description) . '</dd>';
                }
                echo '</dl>';
            }
            if (!empty($entry['radio'])) {
                echo '<h2>' . esc_html__('Commands sent from JS8Call over RF', 'anything-goes-bbs') . '</h2><dl>';
                foreach ($entry['radio'] as $command => $description) {
                    echo '<dt><code>' . esc_html($command) . '</code></dt><dd>' . esc_html($description) . '</dd>';
                }
                echo '</dl>';
            }
            echo '<h2>' . esc_html__('See also', 'anything-goes-bbs') . '</h2><ul>';
            foreach ($entry['related'] as $related) {
                echo '<li>';
                self::link('help/' . $related . '/', $topics[$related]['title']);
                echo '</li>';
            }
            echo '</ul></article>';
        }
        echo '</div></main>';
    }

    private static function link(string $path, string $label): void
    {
        echo '<a href="' . esc_url(CM_FIDO_BBS_URL::url($path)) . '">' . esc_html($label) . '</a>';
    }

    private static function topics(): array
    {
        return [
            'packet-forwarding' => [
                'title' => __('Packet and VARA mailbox forwarding', 'anything-goes-bbs'),
                'summary' => __('Sysop scheduling, port selection and queue visibility.', 'anything-goes-bbs'),
                'browser' => [
                    __('Sysops enable a forwarding partner and FBB blocked mode in Packet BBS Forwarding. Use C 1 XX9XXX for a direct AX/IP MAP, or C 3 XX9XXX for a configured, enabled and transmit-capable KISS, BPQtoAGW or VARA HF port with logical number 3. Use one command per line, followed by BBS if needed. XX9XXX is a remote placeholder.', 'anything-goes-bbs'),
                    __('Allowed times and TIMES script bands use the WordPress time zone. Set forward and reverse intervals and Request reverse as desired. Disable NET/ROM mailbox for direct RF ports. The selected worker runs the exchange and uses the same mail delivery queue. Port 2 and JS8 cannot be selected for FBB.', 'anything-goes-bbs'),
                    __('For a Port 1 MAP, Maintain link opts that peer into reconnect and idle AX.25 validation while Automatic link initiation is enabled. It defaults off. Direct FBB sessions may still disconnect; reconnect respects FBB and terminal reservations. Restart the AX/IP worker after saving.', 'anything-goes-bbs'),
                    __('Check the forwarding card for status and next poll, and the selected radio worker for diagnostics. Failed outbound exchanges defer all automatic attempts to that peer on that port for five minutes, without changing partner cards. SID failures report capability reasons; timeouts report the session phase in the journal. A modem connection alone does not establish message delivery. Known inbound BIDs are rejected without duplicate inserts; active reservations are deferred, and genuine reservation errors appear in the worker journal. VARA HF supports outbound calls and reverse pickup within those sessions; ordinary incoming terminal connections are unchanged.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'FWD QUEUE [call]' => __('Sysop: display pending routed mail and deliveries.', 'anything-goes-bbs'),
                    'FWD call NOW' => __('Sysop: request one immediate Port 1 poll, overriding the retry cooldown but not allowed times or link reservations. Scheduled RF uses the forwarding card.', 'anything-goes-bbs'),
                    'FWD call seconds / FWD call REV seconds' => __('Sysop: adjust forward and reverse intervals.', 'anything-goes-bbs'),
                ],
                'related' => ['getting-started'],
            ],
            'aprs-gateway' => [
                'title' => __('APRS-IS gateway', 'anything-goes-bbs'),
                'summary' => __('RF message delivery, associated station positions and per-port downlink paths.', 'anything-goes-bbs'),
                'browser' => [
                    __('Sysops select eligible receive and RF downlink ports in APRS settings. Only eligible messages to recently directly heard RF stations are gated; Internet-only positions are not broadcast.', 'anything-goes-bbs'),
                    __('Optionally enable associated sender position gating. After a message is accepted by the RF transport, the gateway uses recent compatible APRS-IS position history for the exact sender on that same port. Unchanged positions are suppressed for 30 minutes. The option defaults off and does not confirm reception.', 'anything-goes-bbs'),
                    __('Set a separate APRS-IS RF downlink digipeater path for each enabled radio port. Blank means direct; WIDE1-1 is an example. The path affects gated messages and their associated positions, not local station or weather beacons, messaging or Mail For notices.', 'anything-goes-bbs'),
                ],
                'related' => ['getting-started'],
            ],
            'getting-started' => [
                'title' => __('Getting started', 'anything-goes-bbs'),
                'summary' => __('Sign in, request approval, and open the terminal.', 'anything-goes-bbs'),
                'browser' => [
                    __('Use Log in from the BBS home page. If Create an account is available, register there first.', 'anything-goes-bbs'),
                    __('Open Packet Profile, enter your own callsign, and save the request. Wait for approval before sending Packet mail or using transmit functions. While pending, you can read enabled areas and use Contact Sysop. Access also depends on the feature being enabled.', 'anything-goes-bbs'),
                    __('Open Terminal from the BBS home when it is available. The Node prompt is the entry point for Packet commands. Use Contact Sysop from the BBS home if you need help with access.', 'anything-goes-bbs'),
                    __('XX9XXX is a placeholder for a remote callsign. Replace it with the station you intend to contact. KO4YAW identifies the reference station in radio examples.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/profile/' => __('Packet Profile', 'anything-goes-bbs'),
                    'terminal/' => __('Browser terminal', 'anything-goes-bbs')],
                'commands' => ['HELP' => __('List commands at your current prompt.', 'anything-goes-bbs'),
                    'MENU ROOT / BACK / HELP MENU' => __('When assigned a custom Node menu, return to the root, go up a level or show entry help. MENU reopens the menu; MENU OFF restores direct commands. All normal access checks remain in force.', 'anything-goes-bbs'),
                    'MENU / MENU OFF' => __('Use bundled or sysop-uploaded ANSI screens and arrow-key navigation on compatible Telnet, SSH and browser terminals, or return to native text. DISPLAY ANSI (alias for DISPLAY CP437) selects ANSI graphics using the client-compatible encoding; DISPLAY UTF8 uses Unicode; DISPLAY TEXT (alias for DISPLAY ASCII) restores native text. Normal mode redraws the menu when the display changes; type the full number and Enter to choose a numbered entry. Expert mode suppresses automatic menus but MENU and HELP still work. RF always uses text.', 'anything-goes-bbs'),
                    'ANSI message lists' => __('In Echomail and Packet bulletin areas, ANSI readers show aligned message number, unread status, sender, UTC date and time, and subject at 68 columns or wider; narrower screens use compact lists. An asterisk marks unread messages.', 'anything-goes-bbs'),
                    'BBS' => __('Open the Packet BBS from the Node prompt.', 'anything-goes-bbs'),
                    'FIDO' => __('Open the FidoNet menu from the Node prompt.', 'anything-goes-bbs'),
                    'BYE' => __('End the session.', 'anything-goes-bbs')],
                'related' => ['packet-personal', 'packet-stations'],
            ],
            'packet-personal' => [
                'title' => __('Packet Personal Mail', 'anything-goes-bbs'),
                'summary' => __('Read, compose, and reply to messages addressed to a callsign.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open Packet Station, then Personal Mail. Select a message to read it and use Reply to answer. Check Sent or queued messages to see the status of outgoing mail.', 'anything-goes-bbs'),
                    __('For public RF mail, clear pickup and Home BBS. Choose Send Direct, Automatic Route or Send via Relay for MSG. For Deposit at Remote JS8 Mailbox, enter the mailbox station separately from the recipient. Only the body goes on air, up to 160 characters including attribution. Check JS8 Outbox for progress.', 'anything-goes-bbs'),
                    __('Open JS8 group mail in Personal Mail to subscribe or unsubscribe. Both port approval and your opt-in are required. Group copies stay local even with RF pickup set to All.', 'anything-goes-bbs'),
                    __('For local JS8 pickup, enter XX9XXX@JS8 or check Store for JS8 Pickup. XX9XXX is a placeholder. The suffix checks the box. Clear the box to return to Packet. Leave Home BBS blank. Enter a subject and one line of up to 160 JS8 characters. The uppercase body is held for pickup with a message ID. No immediate RF or Packet forwarding occurs.', 'anything-goes-bbs'),
                    __('Authorized Internet mail senders may enter SMTP:recipient@example.org, leave Home BBS blank and select normal delivery. Attach up to three files totaling 1 MiB. Received Internet attachments are available only in your own message or through authenticated POP3S. Terminal SP SMTP: is text-only; Packet, JS8 and QWK do not transfer these attachment bytes.', 'anything-goes-bbs'),
                    __('When the sysop uses a shared provider mailbox, only mail mapped to your approved linked callsign is imported into your Personal Mail.', 'anything-goes-bbs'),
                    __('Use Compose Personal Mail to enter the destination callsign, subject, and body. Sending requires an approved Packet profile with Permit Email. Enter a route only if you know the destination BBS or the sysop gives you one.', 'anything-goes-bbs'),
                    __('JS8 mail delivered to your callsign appears here too. The JS8 RF pickup setting controls which of your own messages can be transmitted in response to an RF query. The sysop controls whether the port offers pickup.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/personal/' => __('Open Personal Mail', 'anything-goes-bbs')],
                'commands' => ['BBS' => __('Open the Packet BBS.', 'anything-goes-bbs'),
                    'LP' => __('List Personal Mail.', 'anything-goes-bbs'),
                    'RP 123' => __('Read personal message 123 from the Packet BBS prompt.', 'anything-goes-bbs'),
                    'SP XX9XXX' => __('Compose a Personal Message for the specified callsign.', 'anything-goes-bbs'),
                    'SP SMTP:recipient@example.org' => __('Submit authorized Internet text mail; use browser Personal Mail or an email client for attachments.', 'anything-goes-bbs')],
                'related' => ['packet-bulletins', 'js8'],
            ],
            'packet-bulletins' => [
                'title' => __('Packet Bulletins', 'anything-goes-bbs'),
                'summary' => __('Browse public Packet discussions, post, and follow up.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open Packet Station, then Bulletins. Select an area and a message. Use Show Unread to narrow a list or Mark All Read to clear its unread count.', 'anything-goes-bbs'),
                    __('Use the area compose action to start a bulletin. Use Reply on an existing bulletin for a public follow-up, or Reply to Sender for a private reply. Area permissions and moderation apply.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/bulletins/' => __('Open Packet Bulletins', 'anything-goes-bbs')],
                'commands' => ['BBS' => __('Open the Packet BBS.', 'anything-goes-bbs'),
                    'AREAS' => __('List bulletin areas.', 'anything-goes-bbs'),
                    'AREA <tag>' => __('Select a bulletin area by its tag.', 'anything-goes-bbs'),
                    'LB' => __('List bulletins.', 'anything-goes-bbs'),
                    'SR 123' => __('Compose a follow-up to bulletin 123 in the selected area.', 'anything-goes-bbs')],
                'related' => ['packet-personal', 'offline-mail'],
            ],
            'fidonet' => [
                'title' => __('FidoNet NetMail and EchoMail', 'anything-goes-bbs'),
                'summary' => __('Use private FidoNet mail and public discussion areas.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open NetMail to read private messages. If Compose is available, enter the recipient name and FidoNet address, then the subject and body.', 'anything-goes-bbs'),
                    __('Open EchoMail groups to browse areas and read messages. Use the area compose action to start a discussion, or Reply from within a message to continue it. Posting depends on verification and the area rules.', 'anything-goes-bbs'),
                ],
                'links' => ['netmail/' => __('Open NetMail', 'anything-goes-bbs'), 'echomail/' => __('Browse EchoMail groups', 'anything-goes-bbs')],
                'commands' => ['FIDO' => __('Open the FidoNet prompt.', 'anything-goes-bbs'),
                    'NETMAIL' => __('Select private NetMail from the FidoNet prompt.', 'anything-goes-bbs'),
                    'AREAS' => __('List EchoMail areas.', 'anything-goes-bbs'),
                    'AREA <tag>' => __('Select the EchoMail area.', 'anything-goes-bbs'),
                    'L' => __('List messages in the current mailbox or area.', 'anything-goes-bbs')],
                'related' => ['getting-started', 'offline-mail'],
            ],
            'js8' => [
                'title' => __('JS8', 'anything-goes-bbs'),
                'summary' => __('Explore the Received Map, query a station, and pick up JS8 mail.', 'anything-goes-bbs'),
                'browser' => [
                    __('Stations heard without a known grid appear as Grid Unknown when their receive activity is retained; map markers and distance require a valid grid. Open a station card to see recent activity, Send Query, and Send Message when available. Send Message supports directed text, MSG, and MSG TO:. Latest Transmission shows queueing, modem submission, and observed TX or ACK events for your last request. From a received station’s map pin, use View station to open its card. The pin popup shows the latest HEARING list from that station when available, including replies addressed to another station that the BBS overheard. Station activity can include decoded over-the-air mail and pickup requests.', 'anything-goes-bbs'),
                    __('Show Routes previews automatic paths and estimated transmissions. Green lines indicate direct, blue preferred relay and dashed orange alternate. All stations need visible positions to draw a path. Use Send Direct, Automatic Route or Send via Relay under Send Query or Send Message. Enter one approved preferred relay for manual routing.', 'anything-goes-bbs'),
                    __('Open JS8 Outbox on the map or in Personal Mail to check your requests or cancel before submission. Use the same ID with TRACK in the Console. Sysops can review relay stations, current links, forwarding queue and delivery history in Packet Ports.', 'anything-goes-bbs'),
                    __('After an individual JS8 MSG transmission completes, Personal Mail shows a sent copy marked Sent via JS8 (delivery unconfirmed). Direct copies use the Console message and recipient rules; the remote mailbox decides whether to accept a deposit. The copy is not forwarded by Packet or another mode. A possible ACK does not confirm delivery.', 'anything-goes-bbs'),
                    __('Use Send Query to select a port and command. Use a verified station match or enabled cross-callsign access on a connected transmit-enabled port. A queued request can still be waiting for transmission.', 'anything-goes-bbs'),
                    __('Read delivered JS8 messages in Packet Personal Mail. By default, only JS8-origin messages are eligible for RF pickup. You can opt into all eligible Personal Mail or turn RF pickup off. RF callers can hear the content sent over the air.', 'anything-goes-bbs'),
                    __('Use Show local times to display map and route timestamps in your browser time zone. Clear it to show UTC. The browser remembers your choice.', 'anything-goes-bbs'),
                    __('Use Show orange PSK Reporter pins to plot internet-reported receivers with a grid. The browser remembers your choice. Local RF pins are colored by band; purple marks the BBS station. Band filters apply to both local pins and orange PSK Reporter pins. Current radio bands follows connected JS8Call, JS8Net and JS8Modem ports with fresh dial information; unknown bands are not guessed.', 'anything-goes-bbs'),
                    __('Station cards and local RF and orange PSK Reporter map popups show approximate distance in miles and kilometers from the configured BBS Maidenhead grid to the reported station grid center. Distance is omitted when either grid is missing or invalid. All existing station fields and band filters remain.', 'anything-goes-bbs'),
                    __('Choose Heard within to filter station cards, activity, local pins, orange PSK Reporter pins and Who heard us? by time and band. Select 30 minutes or 1, 2, 6, 12 or 24 hours. Select Heard Groups to collapse or reopen it. The browser remembers both settings. Route lookup accepts a callsign and optional band, and shows evidence without transmitting or retuning. A station heard on several bands has separate observations; a shared grid pin lists all visible bands. A mismatching or unknown selected transmit band prompts a warning.', 'anything-goes-bbs'),
                    __('Sysops can enable the private Radio Activity Log per JS8 port in Radio Ports. Inbound, outbound, overheard traffic, decoded content and radio events have independent options. WordPress administrators can filter, print and export the archive. The map and MON remain recent activity, not permanent logs. A TX request is not proof of transmission; only modem API observations are available.', 'anything-goes-bbs'),
                    __('Replace XX9XXX with the intended remote callsign and port 7 with the configured port number when needed.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/js8map/' => __('Open the JS8 Received Map', 'anything-goes-bbs'),
                    'packet/personal/' => __('Open Personal Mail', 'anything-goes-bbs')],
                'commands' => ['JS8 HELP' => __('Show available JS8 commands.', 'anything-goes-bbs'),
                    'MON 7' => __('Watch activity on the selected port. JS8Call ports show received RF text, including over-the-air mail. JS8Net ports show decoded frames and locally assembled observations (not verified messages). Use MON OFF to stop.', 'anything-goes-bbs'),
                    'JS8 7 XX9XXX HEARING?' => __('Ask which stations the destination hears. Other queries include SNR?, INFO?, GRID?, STATUS?, WX?, and QUERY CALL followed by a callsign and question mark.', 'anything-goes-bbs'),
                    'JS8 CONSOLE 7' => __('Open the full-screen JS8 console. There, type XX9XXX HEARING? directly or type EXIT to return.', 'anything-goes-bbs'),
                    'JS8Modem' => __('On JS8Modem ports, verified directed messages enter message services; separately enabled BBS heartbeat replies may use normal decoded heartbeat frames. Sysop SPEED NORMAL, FAST or SLOW selects transmit speed only; all supported A/B/E receive modes stay enabled. SPEED and RIG STATUS report both. TX completion is not delivery confirmation. Complete checksum-less SNR?, INFO?, GRID?, STATUS? and HEARING? queries to the station or a subscribed group may receive enabled BBS replies; custom groups need modem support. Checksum-verified direct QUERY CALL also uses BBS query controls. Eligible heartbeat mail offers trigger automatic pickup when enabled. Complete checksum-less weather, bulletin and microblog text uses only its enabled service. HEARD and map reports mark partial HEARING lists; only fully delimited decoded calls are retained. Matching ACKs are possible matches only. The explicit bare QUERY MSGS marker permits an eligible mailbox-list request under JS8 Mail and RF Pickup settings. Other missing or failed checksums cannot authorize mail or relay actions. Native JS8Call controls are unavailable.', 'anything-goes-bbs'),
                     'JS8 CONSOLE 8' => __('Open the JS8Net receive-only Console: decoded frames, assembled observations, Heard Groups and read-only rig/RX diagnostics. RF transmission, mailbox handling and automatic microblog storage are unavailable.', 'anything-goes-bbs'),
                    'CLEAR / RESET' => __('Clear your JS8 Console screen and keep monitoring the same port. Both commands preserve your display settings, messages and logs.', 'anything-goes-bbs'),
                    'DEBUG [ON|OFF]' => __('In the JS8 Console, type DEBUG to check your setting. DEBUG ON shows PTT, frames, API responses, retries and receive protection details. DEBUG OFF (default) shows assembled text, identifiable incomplete observations, and available frequency and offset. Failures remain visible.', 'anything-goes-bbs'),
                    'SHOWHB [ON|OFF]' => __('Type SHOWHB to check your setting. SHOWHB OFF hides routine received heartbeats and their SNR replies. SHOWHB ON (default) restores them. Mail offers stay visible. Both display settings apply immediately and follow your account across ports and logins. MON and radio operation are unchanged.', 'anything-goes-bbs'),
                    'MSG TO:XX9XXX MESSAGE' => __('Store locally without transmitting. A space after the colon is optional. Use a verified station operator and an enabled JS8 Mail port. The ID is available to eligible recipients through heartbeat offers and QUERY MSGS. Personal Mail also accepts XX9XXX@JS8.', 'anything-goes-bbs'),
                    'XX9XXX MSG MESSAGE' => __('In the JS8 Console, send a message for storage at the destination. Use XX9XXX MSG TO:XX9XXX MESSAGE to specify a recipient. Replace each placeholder with the intended callsign.', 'anything-goes-bbs'),
                    'XX9XXX QUERY MSGS / XX9XXX QUERY MSG ID' => __('Use these commands or MAILBOX XX9XXX followed by GET ID. The console shows the reply and saves matched messages in Personal Mail as read. Sysops can enable automatic pickup of directed mailbox offers on a JS8Call port. Automatically retrieved mail is saved unread.', 'anything-goes-bbs'),
                    'XX9XXX MESSAGE / XX9XXX>MESSAGE' => __('Use a space for direct text. In the Console, XX9XXX is a placeholder. For forwarding use RELAYCALL>DESTCALL>MESSAGE with distinct calls. Native paths require an enabled port, unblocked relay, band and traffic type. Both roles default off. ROUTE shows observations only.', 'anything-goes-bbs'),
                    'SEND XX9XXX TEXT / SEND XX9XXX MSG TEXT' => __('Console only. Replace XX9XXX with the destination. SEND selects a recent two-way path on the current port and channel. Direct comes first, then unblocked relays. Persistent MSG forwarding is a separate port choice. Use TRACK ID to check progress. Ordinary direct text and local pickup keep their existing behavior.', 'anything-goes-bbs'),
                    'RELAY RELAYCALL DESTCALL TEXT / SEND VIA RELAYCALL DESTCALL TEXT' => __('In JS8 Console replace both calls with distinct stations. For a deposit use MSG followed by the body in place of TEXT. Cross-callsign and relay permissions must both be enabled. The BBS assigns a tracking number.', 'anything-goes-bbs'),
                    'Cross-callsign transmissions' => __('Packet Ports → JS8 cross-callsign transmissions defaults off. When enabled, all signed-in approved users with verified callsigns can send unless blocked. Enter one blocked WordPress ID or callsign per line. Blank permits all eligible users. The default is five attempts per user per hour. Web and terminal text and MSG include FROM XX9XXX AT KO4YAW. Queries use the station. Blocks cover both interfaces.', 'anything-goes-bbs'),
                    'Addressed replies' => __('With JS8 Mail enabled, ask for KO4YAW MSG TO:XX9XXX TEXT using the actual station and caller in place of the example and placeholder. Check Personal Mail. TRACK ID shows REPLIED for a unique match within 24 hours. No cross-callsign GET, groups, heartbeat or rig controls.', 'anything-goes-bbs'),
                    'OUTBOX / TRACK ID / CANCEL ID' => __('List your last ten recent or pending requests on this port. TRACK shows the next check, attempt count and UTC transmission history. Even with DEBUG OFF, your numbered Console sends show submission, observed start and completion with duration. TX COMPLETED describes local modem activity. JS8Modem reports unsupported_character or message_cannot_be_encoded_losslessly when the message cannot be encoded safely; correct the text before resubmitting. DELIVERY UNCONFIRMED means the outcome is unknown. A direct ACK has no request ID and is only a possible match. Cancel WAITING_ROUTE, WAITING_RADIO or ROUTE_SELECTED before submission begins. A relay ACK covers the first hop. A destination ACK follows the recorded path. Neither proves mailbox storage or reading.', 'anything-goes-bbs'),
                    'JS8 relay permissions and limits' => __('Sysops configure the JS8Call port under Packet Ports. Enter one blocked relay callsign per line. A blank blacklist permits all stations for enabled roles and traffic. Incoming assessment stays passive until forwarding is enabled. Return ACKs require a second opt-in. Confirm BBS ownership and disable native relaying first. Automatic SEND, persistent outbound deposits and delayed inbound deposits are separate options. RIG STATUS shows the configured roles.', 'anything-goes-bbs'),
                    '@MYGROUP MESSAGE / @MYGROUP SNR?' => __('Send text or queries to a group from the JS8 Console with existing transmit permissions. Use up to eight letters/digits after @ (excluding supported slash separators, such as @GROUP/1). @ALLCALL text is supported. Group replies are live activity; use individual callsigns for MAILBOX and GET. Group heartbeat and relay commands are not supported.', 'anything-goes-bbs'),
                    '@MYGROUP MSG MESSAGE' => __('Send a group storage message once over RF. Subscribed JS8Call stations may store their own copy and send individual ACKs; delivery is not guaranteed. @ALLCALL is not an inbox destination in stock JS8Call.', 'anything-goes-bbs'),
                    'GROUPMAIL [@GROUP ON|OFF]' => __('List eligible groups or change your Personal Mail subscription. At the Node, prefix with JS8. Ask the sysop about the group rule and port subscription. Only complete group MSG traffic from allowed callsigns is eligible. RF identities are unverified.', 'anything-goes-bbs'),
                    'HEARDGROUPS [BAND] / HEARDGROUP @MYGROUP [BAND]' => __('Read passive heard group observations, including stations without grids. New group notifications appear in the console. The JS8 Map includes a band-filtered Heard Groups table. Senders are not proven group members. Discovering a group does not subscribe or transmit.', 'anything-goes-bbs'),
                    'GROUPS ADD @MYGROUP' => __('Sysop only: add a group without removing existing groups. The port card offers Subscribe. On JS8Modem it shows saved and heard groups together, with Subscribe or Unsubscribe in each eligible row. JS8Modem stores groups in the BBS per port; GROUPS REMOVE @MYGROUP removes one. JS8Call uses its native modem list. Discovery does not subscribe or transmit.', 'anything-goes-bbs'),
                    'Microblog Posts' => __('When enabled by the sysop, compatible ham-microblog POST messages are saved in the MICROBLOG Packet Bulletin area. Use BLOG HELP for posting and queries. Replies and third-party redistribution are separate opt-ins.', 'anything-goes-bbs'),
                    'BLOG REPOST ID' => __('Station sysops may repeat an allowed original group post once. In Packet Ports choose Microblog redistribution, allowed authors, age, spacing and hourly and daily limits. Automatic mode considers only new posts. BLOG HOLD pauses reposts. BLOG ANNOUNCE is for local station posts.', 'anything-goes-bbs'),
                    'Directed receive protection' => __('Enabled by default, six configurable slots. Unrelated transmissions wait after queries or directed receive activity. Heartbeat replies with or without a mail offer leave the timer unchanged. RIG STATUS shows protection.', 'anything-goes-bbs'),
                    'Automatic Response Ownership' => __('Sysops choose a mode per JS8Call port in Packet Ports. Confirmation saves separately from the selected mode. Conservative requires native AUTO off for BBS storage ACKs, pickup replies, heartbeat mail offers, standard queries and microblog replies. BBS managed permits AUTO on after confirming only the local callsign is allowlisted and native HB and HB ACK are off. JS8Call managed suppresses those BBS responses. The API cannot verify the allowlist. Use RIG STATUS to check the mode and modem settings.', 'anything-goes-bbs'),
                    'JS8 transmit queue and RX diagnostics' => __('Sysops can open Packet Ports → JS8 routing and delivery → Forwarding Queue or use TXQUEUE [ID] on the selected Console port. TXQUEUE CANCEL ID cancels a numbered pending request. TXQUEUE HOLD pauses new BBS transmissions while deadlines continue. TXQUEUE RESUME leaves HALT and blog holds intact. RX STATUS shows protection and the eligible reply peer. RX BUFFERS shows incomplete assemblies without text; JS8Modem shows recent frame progress, not an authoritative live inventory. JS8Modem Console observations show available estimated frequency and decoded offset in Hz. DEBUG ON shows frames and modem reasons such as missing_slot; MON retains full observations. Recent polled dial and derived RF frequency are approximate; observations remain unverified. Mailbox exchanges precede heartbeats and forwarding gets regular turns.', 'anything-goes-bbs'),
                    'RIG STATUS / HB STATUS' => __('Sysops can use RIG STATUS, FREQ, BAND, OFFSET, SPEED, FREE, FILTER, GROUPS, VERSION and HB STATUS in the JS8 Console or port card. Holds report their cause. Eligible JS8Modem interruption holds show capability discovery until the modem is ready, then report unsupported recovery or the wait for stable idle and PTT-off checks. Recovery can release the hold after the configured delay; manual and unknown holds require RIG RESUME. HALT and TUNE ON/OFF hold BBS TX; TUNE stops at the configured 5–30 second timeout.', 'anything-goes-bbs'),
                    'ACK observation window' => __('Direct MSG requests are watched for a possible ACK after TX completion. The port setting defaults to three minutes. Manual and scheduled heartbeats and BBS heartbeat replies wait while ACK windows are open, then retry when the radio is ready. ACKs do not prove delivery, and an ambiguous ACK is not assigned.', 'anything-goes-bbs'),
                    'HB / JS8 HB 7' => __('Sysops can request a manual heartbeat in the console or from the Node. The Received Map also offers Send Heartbeat when a transmit-enabled port is connected. Busy or cooldown heartbeat requests retry for up to five minutes. Use DEBUG ON or MON to see matching API responses and possible modem TX stages for manual and scheduled heartbeats. On JS8Modem, heartbeat audio offsets use recent decodes between 500 and 950 Hz with 500 Hz fallback; a clear frequency is not guaranteed. With Auto Respond to Heartbeats enabled, decoded normal heartbeat frames can trigger BBS SNR replies; alternate CQ frames cannot. Neither API nor TX stages confirm RF delivery.', 'anything-goes-bbs'),
                    'KO4YAW BULLS? / KO4YAW INFO?' => __('Sysops can address the local base callsign for a private JS8 Console reply without RF. BULLS? is a local alias for BULL?. XX9XXX is a placeholder for a remote station.', 'anything-goes-bbs'),
                    'XX9XXX BULL AREAS?' => __('List the area tags available over JS8. MORE indicates the list did not fit in one reply.', 'anything-goes-bbs'),
                    'XX9XXX BULL? / XX9XXX BULL WX?' => __('List up to three recent Packet Bulletins from a BBS that offers JS8 access. The second form selects one area.', 'anything-goes-bbs'),
                    'XX9XXX BULL 124? / XX9XXX BULL BEFORE 124?' => __('Read the bulletin or list older entries. You can also put an area before BEFORE. Long replies include a two-line preview and a short link to the regular signed-in web view.', 'anything-goes-bbs'),
                    'XX9XXX SNR -15 / XX9XXX INFO TEXT / XX9XXX GRID DM79' => __('In the console, send a signal report, station information, or grid locator.', 'anything-goes-bbs'),
                    'XX9XXX AGN? / XX9XXX HW CPY? / XX9XXX QSL?' => __('Ask for a repeat, a copy report, or confirmation.', 'anything-goes-bbs'),
                    'XX9XXX QSL / YES / NO / RR / FB / 73 / SK / DIT DIT' => __('Put one of these replies or sign-offs after the destination callsign.', 'anything-goes-bbs'),
                    'XX9XXX BULL WX BEFORE 124?' => __('List older bulletins in one area using the last listed ID as the cursor. Omit WX to list older bulletins across available areas.', 'anything-goes-bbs'),
                    'JS8 HEARD XX9XXX [band]' => __('Read the latest saved HEARING report, optionally filtered by band. Inside the console, use HEARD XX9XXX 20M.', 'anything-goes-bbs'),
                    'JS8 WHOHEARD [band]' => __('List all recent reports of stations hearing the BBS. Use JS8 WHOHEARD 20M to filter both sources. Inside the console, use WHOHEARD or WHOHEARD 20M.', 'anything-goes-bbs'),
                    'JS8 ROUTE XX9XXX [band]' => __('Show ranked text routes and alternate paths at the Node or in the Console. ROUTE XX9XXX uses the current Console port. The map shows advisory observations. Lookups never transmit.', 'anything-goes-bbs'),
                    'JS8 PICKUP [JS8|ALL|OFF]' => __('From the Node prompt, show or change your own RF pickup preference. Exit the JS8 Console before using this command.', 'anything-goes-bbs')],
                'radio' => ['KO4YAW MSG TO:XX9XXX TEST MESSAGE' => __('Deposit a message for the specified callsign. Unverified or new recipients can use guest pickup while their message is held.', 'anything-goes-bbs'),
                    'KO4YAW QUERY MSGS' => __('Request the first eligible unread message ID and the remaining count.', 'anything-goes-bbs'),
                    'KO4YAW QUERY MSG 123' => __('Request message 123. A long-message notice points to the website. RF pickup leaves the inbox read status unchanged.', 'anything-goes-bbs')],
                'related' => ['packet-stations', 'packet-personal'],
            ],
            'packet-stations' => [
                'title' => __('Packet Stations and Chat', 'anything-goes-bbs'),
                'summary' => __('Find a Packet node or route, connect, and join chat.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open Packet Station for Nodes, Routes, and heard-station information. Use these views to identify a destination before connecting from the Node prompt.', 'anything-goes-bbs'),
                    __('Packet Routes lists connected peers first, then other peers by last heard time, with unheard peers last. Heard within 30 minutes includes accepted broadcasts and does not guarantee a connection. Last direction and NET/ROM evidence belong to the previous session. Node-Node can reflect an accepted NET/ROM frame or an acknowledged outbound NET/ROM frame.', 'anything-goes-bbs'),
                    __('Expand Outbound NODES for remaining fragments and estimated completion. Each AX/IP partner normally gets a fragment every five seconds. Route expiry risk flags a projected or completed broadcast lasting at least an hour. A completed local send does not establish reception.', 'anything-goes-bbs'),
                    __('Open Packet Chat from Packet Station when enabled. Select or enter a topic, then type your message.', 'anything-goes-bbs'),
                    __('If configured by the sysop, mapped topics exchange messages and presence with Convers channels. Chat links shows connection status; directed messages require an unambiguous online recipient.', 'anything-goes-bbs'),
                    __('Replace XX9XXX with the actual destination callsign.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/nodes/' => __('Browse Packet Nodes', 'anything-goes-bbs'),
                    'packet/routes/' => __('Browse Packet Routes', 'anything-goes-bbs'), 'packet/chat/' => __('Open Packet Chat', 'anything-goes-bbs')],
                'commands' => ['NODES' => __('List nodes.', 'anything-goes-bbs'),
                    'ROUTES' => __('List routes available to the node.', 'anything-goes-bbs'),
                    'MHEARD <port>' => __('List recently heard stations on the selected port. JS8Call, JS8Net and JS8Modem show decoded source observations; callsigns are not authenticated.', 'anything-goes-bbs'),
                    'CONNECT XX9XXX' => __('Connect to the selected station using an available route.', 'anything-goes-bbs'),
                    '/DISCONNECT' => __('Leave a connected session and return to the Node.', 'anything-goes-bbs'),
                    'CHAT [topic]' => __('Join packet chat when enabled.', 'anything-goes-bbs')],
                'related' => ['getting-started', 'js8'],
            ],
            'files' => [
                'title' => __('Files', 'anything-goes-bbs'),
                'summary' => __('Browse areas, download files, and submit uploads.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open Files from the BBS home when available. Choose an area, then read file descriptions and download permitted files. New since previous visit scans newly published files; Browse ZIP lists archive entries without extracting them.', 'anything-goes-bbs'),
                    __('If your account and the area allow uploads, use the Upload action and supply a description. Files awaiting approval remain private until approved. Verified binary Telnet callers can also upload a single file with YMODEM or ZMODEM.', 'anything-goes-bbs'),
                    __('Transit-only FidoNet file echo areas are not available in the caller catalog. Sysops configure downstream delivery, FileFix and replacement approval in WordPress File Settings; ordinary callers cannot manage network subscriptions.', 'anything-goes-bbs'),
                ],
                'links' => ['?caller_files=1' => __('Open Files', 'anything-goes-bbs')],
                'commands' => ['FILES' => __('Open the Files menu from the Node prompt.', 'anything-goes-bbs'),
                    'NEW [date]' => __('Scan since your previous Files visit, or use a publication date in YYYY-MM-DD format.', 'anything-goes-bbs'),
                    'BROWSE ID [page]' => __('List supported ZIP, TAR, 7z, RAR, ARJ and LZH archive contents without extracting files; additional formats require the optional server decoder.', 'anything-goes-bbs'),
                    'MARK ID / UNMARK ID' => __('Select or deselect files for a batch of up to 20.', 'anything-goes-bbs'),
                    'BATCH [LIST|CLEAR|YMODEM|ZMODEM]' => __('Review, clear or transfer the selection in one binary Telnet session.', 'anything-goes-bbs'),
                    'UPLOAD [YMODEM|ZMODEM] AREA-ID DESCRIPTION' => __('Send one file via YMODEM or ZMODEM over binary Telnet for sysop review.', 'anything-goes-bbs'),
                    'HELP' => __('Show the commands available in the Files menu. Use a compatible terminal client for binary transfers.', 'anything-goes-bbs')],
                'related' => ['doors', 'offline-mail'],
            ],
            'doors' => [
                'title' => __('Doors', 'anything-goes-bbs'),
                'summary' => __('Launch a game or utility configured by the sysop.', 'anything-goes-bbs'),
                'browser' => [
                    __('Check the Terminal link on the BBS home. Door availability depends on the terminal transport and the sysop configuration. Use Telnet or SSH for doors that require those transports.', 'anything-goes-bbs'),
                    __('Open Doors, select a listed program, and use its help or quit command. Confirmed native browser doors accept general printable and navigation keys and an 80×25 ANSI display subset. Ctrl+C, Ctrl+D, Ctrl+Z and other non-game control keys are blocked. Use the game’s quit command or Disconnect to end the session; use Telnet or SSH for incompatible doors.', 'anything-goes-bbs'),
                ],
                'links' => ['terminal/' => __('Open the browser terminal', 'anything-goes-bbs')],
                'commands' => ['DOORS' => __('List available doors from the Node prompt.', 'anything-goes-bbs')],
                'related' => ['getting-started', 'files'],
            ],
            'offline-mail' => [
                'title' => __('Offline Mail (QWK/REP)', 'anything-goes-bbs'),
                'summary' => __('Read selected areas offline, optionally include private Personal Mail and FTN NetMail, and upload replies.', 'anything-goes-bbs'),
                'browser' => [
                    __('Choose areas on the Packet Bulletin or EchoMail listing using Subscribe and Download. Then open Offline Mail from the BBS home to create a QWK packet.', 'anything-goes-bbs'),
                    __('Download the packet, confirm the saved download when prompted, and open it in a QWK reader. Save replies as a REP packet and upload it from Offline Mail. Normal area permissions and moderation still apply. Verified linked callers can opt in to private Personal Mail and FTN NetMail (conference 0); replies use the existing owned message and original sender/address; new private messages use conference 0 without a reference and an explicit destination (callsign, CALL@route, CALL@JS8, SMTP with TO: email or FTN with ADDRESS: and TO: body lines). Normal permissions apply. Keep downloaded private packets confidential.', 'anything-goes-bbs'),
                ],
                'links' => ['?offline_mail=1' => __('Open Offline Mail', 'anything-goes-bbs')],
                'commands' => ['QWK HELP' => __('Show available offline mail commands.', 'anything-goes-bbs'),
                    'QWK DOWNLOAD' => __('Request a QWK download using your terminal client’s transfer support.', 'anything-goes-bbs'),
                    'QWK UPLOAD [YMODEM|ZMODEM]' => __('Upload one REP file from a binary Telnet client; other terminals use web transfer.', 'anything-goes-bbs'),
                    'QWK PRIVATE ON / OFF' => __('Include or exclude your private Personal Mail and FidoNet NetMail from QWK downloads.', 'anything-goes-bbs'),
                    'QWK WEB' => __('Get a browser transfer code when supported.', 'anything-goes-bbs')],
                'related' => ['packet-bulletins', 'fidonet'],
            ],
        ];
    }
}
