<?php
declare(strict_types=1);
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-cm-fido-native-help.php';

/** Build translated help only on demand. Terminal identity is independent of WordPress login. */
final class CM_FIDO_Help_Registry
{
    public static function topics(bool $sysop = false): array
    {
        $topics = [
            'getting-started' => [
                'title' => __('Getting started', 'anything-goes-bbs'),
                'summary' => __('Sign in, request approval, and open the terminal.', 'anything-goes-bbs'),
                'browser' => [
                    __('Start with Messaging > Combined Inbox for private mail. Choose Messaging > Packet Bulletins for public posts or Utilities > Routes for packet routes. On the web choose Help > Menu guide. At the Node prompt type HELP menus.', 'anything-goes-bbs'),
                    __('On the web, use Log in on the BBS welcome page. If Create an account is available, register there first.', 'anything-goes-bbs'),
                    __('For terminal registration use NEW at the Telnet login if applications are enabled. Telnet sends credentials in clear text. Use /ABORT to cancel. Interactive AX/IP offers an HTTPS application link.', 'anything-goes-bbs'),
                    __('On the web, open Settings > Edit Packet profile or request a callsign. Enter your own callsign and save the request. Wait for approval before sending Packet mail or using transmit functions. While pending, you can read enabled areas and use Contact Sysop. Access also depends on the feature being enabled.', 'anything-goes-bbs'),
                    __('On the web, open Utilities > Web Terminal when it is available. The Node prompt is the entry point for Packet commands. Use Help > Contact Sysop if you need help with access.', 'anything-goes-bbs'),
                    __('XX9XXX is a placeholder for a remote callsign. Replace it with the station you intend to contact. KO4YAW identifies the reference station in radio examples.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/profile/' => __('Packet Profile', 'anything-goes-bbs'),
                    'terminal/' => __('Browser terminal', 'anything-goes-bbs')],
                'commands' => ['HELP' => __('List commands at your current prompt.', 'anything-goes-bbs'),
                    'VERSION / V' => __('At the interactive node, show the running version and package identity. Compare with the BBS page footer after an update. The JS8 console has its own VERSION command.', 'anything-goes-bbs'),
                    'STATUS' => __('Check approval at the node. Pending callers can use BBS then SP SYSOP to contact the operator. LP lists replies and RP n reads one.', 'anything-goes-bbs'),
                    'MENU ROOT / BACK / HELP MENU' => __('Return to the main or assigned menu, go up a level or show help for the visible menu. MENU reopens the menu; MENU OFF restores direct commands. All normal access checks remain in force.', 'anything-goes-bbs'),
                    'MENU / MENU OFF' => __('Use bundled or sysop-uploaded ANSI screens and arrow-key navigation on compatible Telnet, SSH and browser terminals, or return to native text. DISPLAY ANSI (alias for DISPLAY CP437) selects ANSI graphics using the client-compatible encoding; DISPLAY UTF8 uses Unicode; DISPLAY TEXT (alias for DISPLAY ASCII) restores native text. Normal mode redraws the menu when the display changes; type the full number and Enter to choose a numbered entry. Expert mode suppresses automatic menus but MENU and HELP still work. RF always uses text.', 'anything-goes-bbs'),
                    'ANSI message lists' => __('In Echomail and Packet bulletin areas, ANSI readers show aligned message number, unread status, sender, UTC date and time, and subject at 68 columns or wider; narrower screens use compact lists. An asterisk marks unread messages.', 'anything-goes-bbs'),
                    'BBS' => __('Open the Packet BBS from the Node prompt.', 'anything-goes-bbs'),
                    'FIDO' => __('Open the FidoNet menu from the Node prompt.', 'anything-goes-bbs'),
                    'BYE' => __('End the session.', 'anything-goes-bbs')],
                'related' => ['terminal', 'mailbox', 'security', 'packet-personal', 'packet-stations'],
            ],
            'terminal' => [
                'title' => __('Terminal navigation', 'anything-goes-bbs'),
                'summary' => __('Web Terminal, SSH and ANSI Telnet share the same choices. Your permissions and station settings determine which entries appear.', 'anything-goes-bbs'),
                'browser' => [
                    __('Main Menu groups services under File Areas, Messaging, Doors, Chat and Utilities. Settings, Help, Sysop and Log Off are separate. Type BBS at the Node prompt to enter packet mail directly.', 'anything-goes-bbs'),
                    __('Sign in with an approved linked profile for Web Terminal. Use your assigned SSH key or Telnet login on the operator supplied port. Telnet credentials travel in clear text.', 'anything-goes-bbs'),
                    __('Use arrows and Enter or type a full menu number and press Enter. Use 0 or BACK in a standard submenu. MAIN returns to the Main Menu. HELP menus shows the standard layout. Use commands for automation. In a guided form use /ABORT to cancel. In a remote connection use /DISCONNECT first.', 'anything-goes-bbs'),
                    __('On the web, open Settings and choose Station default, Classic, Amber or Green for your terminal menu. SETTINGS THEME GREEN is the equivalent command. The choice is saved for your account across Web Terminal, SSH and ANSI Telnet.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'HELP TOPICS' => __('List topics. Type HELP mailbox to open one.', 'anything-goes-bbs'),
                    'HELP SEARCH words' => __('Find topics by command, service or phrase.', 'anything-goes-bbs'),
                    'GUIDE HELP' => __('Quick navigation and forms.', 'anything-goes-bbs'),
                    'GUIDE TOUR' => __('Review display, navigation, personal mail and station services. Use GUIDE TOUR 1 through GUIDE TOUR 4 to jump to a topic, or GUIDE TOUR DONE or SKIP to dismiss the invitation.', 'anything-goes-bbs'),
                    'MAIN / MENU ROOT' => __('Return to the main or assigned menu. BACK goes up one level.', 'anything-goes-bbs'),
                    'HELP MENU' => __('List entry help for the current menu.', 'anything-goes-bbs'),
                    'BBS / FIDO' => __('Enter packet or FidoNet mail. NODE returns. At the node B or BYE logs off.', 'anything-goes-bbs'),
                    'GUIDE NEWS' => __('Read station news.', 'anything-goes-bbs'),
                    'PASSWD' => __('At the Node prompt, terminal callers can change their terminal password over a private connection. Enter the current password, then the new one twice. Use /ABORT to cancel. Ask the sysop for a reset if you forgot it.', 'anything-goes-bbs'),
                    'GUIDE PROFILE' => __('Check account settings. Use SETTINGS HELP for preferences.', 'anything-goes-bbs'),
                    'GUIDE AREAS' => __('Scan and subscribe to message areas. FIND text searches loaded graphical headers.', 'anything-goes-bbs'),
                ],
                'related' => ['commands', 'native', 'getting-started', 'display', 'mailbox', 'packet-bulletins', 'staff'],
                'links' => [
                    'terminal/' => __('Open Web Terminal', 'anything-goes-bbs'),
                ],
            ],
            'display' => [
                'title' => __('Expert Mode and BBS accounts', 'anything-goes-bbs'),
                'summary' => __('Expert Mode and the BBS account flag suppress automatic menus. Neither grants new permissions.', 'anything-goes-bbs'),
                'browser' => [
                    __('For scripted HF or AX/IP sessions keep the BBS flag set on the partner account. Send BBS at the node prompt for packet mail. RF and BPQ sessions keep native text commands.', 'anything-goes-bbs'),
                    __('Keep login credentials and partner settings current. A linked packet account supplies the BBS flag.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'SETTINGS HELP expert' => __('Use prompt-only operation. MENU still opens the menu on request.', 'anything-goes-bbs'),
                    'SETTINGS HELP normal' => __('Restore normal help. A BBS account still starts at a prompt.', 'anything-goes-bbs'),
                    'MENU OFF' => __('Hide menus this call. Use MENU to reopen.', 'anything-goes-bbs'),
                    'DISPLAY ANSI / DISPLAY UTF8 / DISPLAY TEXT' => __('Choose a compatible display.', 'anything-goes-bbs'),
                ],
                'related' => ['terminal', 'packet-forwarding'],
            ],
            'mailbox' => [
                'title' => __('Personal Mail: Inbox and Sent', 'anything-goes-bbs'),
                'summary' => __('Open Messaging > Combined Inbox or use the web Inbox shortcut. Check the mode, port and status before replying. Queued or transmitted does not confirm receipt.', 'anything-goes-bbs'),
                'browser' => [
                    __('The web Inbox shortcut, interactive terminal sign-in and Personal Mail show unread items out of the visible Inbox total and the number of pending deliveries. Counts use mailbox permissions and refresh on each view or read.', 'anything-goes-bbs'),
                    __('Filter Inbox or Sent by mode and search text. Open a row to reply, forward or save an address. Use Compose for a new text message and the original service for attachments. Trash does not cancel a queued send.', 'anything-goes-bbs'),
                    __('Open Messaging > Mail Tools for Address book, Drafts, Inbox trash and Sent trash. Choose a saved contact in Compose, Reply or Forward. Save draft keeps your text, route and message reference for later in Personal Mail or the terminal.', 'anything-goes-bbs'),
                    __('The original mode is the default. After changing ports use Check modes. An authorized override requires permission to switch and send. Supply a destination for forwards. Only text is forwarded. There is no silent fallback.', 'anything-goes-bbs'),
                    __('In the guided writer finish with /EX, review the destination and type SEND or /ABORT. Direct MAIL REPLY and MAIL FORWARD submit immediately.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'GUIDE IN JS8 / GUIDE IN APRS' => __('Show inbox messages for the selected radio mode.', 'anything-goes-bbs'),
                    'GUIDE IN Internet / GUIDE IN QWKnet / GUIDE IN Local' => __('Filter personal mail by mode.', 'anything-goes-bbs'),
                    'GUIDE IN / GUIDE SENT' => __('Open Inbox or Sent. Select a numbered message.', 'anything-goes-bbs'),
                    'GUIDE SEARCH / GUIDE FINDOUT' => __('Search Inbox or Sent.', 'anything-goes-bbs'),
                    'GUIDE WRITE' => __('Compose with prompts and confirmation.', 'anything-goes-bbs'),
                    'GUIDE BOOK / GUIDE DRAFTS' => __('Open the address book or saved drafts. Use /BOOK and /USE ID from the delivery prompts, or /SAVE in the editor to resume later.', 'anything-goes-bbs'),
                    'SETTINGS NOTIFY' => __('Choose web, terminal or both for per-mode notices, or turn them off. You can also opt out of eligible Packet Mail For and APRS notices by source mode.', 'anything-goes-bbs'),
                    'GUIDE TRASH / GUIDE OUTTRASH' => __('Open deleted received or sent mail. Choose RESTORE to recover.', 'anything-goes-bbs'),
                    'MAIL IN / MAIL SENT' => __('List messages. Use the complete identifier shown.', 'anything-goes-bbs'),
                    'MAIL READ id / MAIL TRASH id / MAIL RESTORE id' => __('Read, remove or recover one item.', 'anything-goes-bbs'),
                    'MAIL MODES id|port' => __('Check allowed reply and forward services.', 'anything-goes-bbs'),
                    'MAIL REPLY id|mode|port|destination|text' => __('Blank mode keeps the original. Submits immediately.', 'anything-goes-bbs'),
                    'MAIL FORWARD id|mode|port|destination|text' => __('Include a destination. Submits immediately.', 'anything-goes-bbs'),
                ],
                'related' => ['delivery', 'security', 'packet-personal', 'terminal'],
                'links' => [
                    '?mailbox=in' => __('Inbox', 'anything-goes-bbs'),
                    '?mailbox=sent' => __('Sent Mail', 'anything-goes-bbs'),
                    '?mailbox=address-book' => __('Address book', 'anything-goes-bbs'),
                    '?mailbox=drafts' => __('Saved drafts', 'anything-goes-bbs'),
                ],
            ],
            'delivery' => [
                'title' => __('Delivery modes and addressing', 'anything-goes-bbs'),
                'summary' => __('Choose the service first. Check the address format for that mode and confirm the selected port.', 'anything-goes-bbs'),
                'browser' => [
                    __('Packet accepts CALL or CALL@BBS. AX/IP uses port 1. For KISS, BPQtoAGW or VARA use the configured route. For JS8 use one callsign and an enabled port. APRS messages have a 67 character limit.', 'anything-goes-bbs'),
                    __('Internet uses an email address. Winlink accepts a callsign or email address with outbound submission enabled. FTN uses Name@zone:net/node.', 'anything-goes-bbs'),
                    __('QWKnet uses peer/name with a mapped alias. QWK/REP is an offline access method. Local mail to SYSOP reaches the station operator.', 'anything-goes-bbs'),
                ],
                'related' => ['mailbox', 'fidonet', 'offline-mail', 'aprs-gateway', 'js8'],
            ],
            'security' => [
                'title' => __('Mail permissions and emergency operations', 'anything-goes-bbs'),
                'summary' => __('Amateur RF is public and unencrypted. Anyone may monitor it. You decide what to transmit. Administrators can review mail.', 'anything-goes-bbs'),
                'browser' => [
                    __('Access depends on your account, mode, action and port. Reply, forward and changing modes have separate permissions. Contact the sysop if a mode is unavailable.', 'anything-goes-bbs'),
                    __('Internet over RF and retrieval of previously read messages default off. Emergency authorization is time limited and scoped to users and ports. Check the active notice before use. Recipient and route checks still apply.', 'anything-goes-bbs'),
                    __('JS8 pickup also requires your opt-in for all eligible personal mail to include Internet messages. Discovery omits read messages.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'JS8 PICKUP [JS8|ALL|OFF]' => __('At the node check or change pickup. ALL remains subject to policy.', 'anything-goes-bbs'),
                ],
                'related' => ['mailbox', 'delivery', 'js8'],
            ],
            'radio' => [
                'title' => __('KISS, VARA and AX/IP', 'anything-goes-bbs'),
                'summary' => __('Check the port and remote callsign before connecting. RF traffic is public.', 'anything-goes-bbs'),
                'browser' => [
                    __('KISS needs the correct TNC endpoint and channel. Use CONNECT with that port to use its learned NET/ROM routes when enabled. For VARA HF check the modem connection and radio availability.', 'anything-goes-bbs'),
                    __('For AX/IP check Packet Routes for recent communication and outbound NET/ROM NODES. A temporary link alone does not confirm a current route.', 'anything-goes-bbs'),
                    __('Sysops can use MON TRACE port peer on AX/IP, KISS or BPQtoAGW to follow setup, retransmissions and disconnects. Enable short payload capture for that peer on the forwarding settings page before using MON TRACE port peer PAYLOAD.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'GUIDE RADIO' => __('Review connect and monitor commands.', 'anything-goes-bbs'),
                    'PORTS' => __('Identify the configured logical port.', 'anything-goes-bbs'),
                    'MON port / MON OFF' => __('Start or stop watching traffic.', 'anything-goes-bbs'),
                    'CONNECT port callsign' => __('Open a link. Use /DISCONNECT to leave the remote station.', 'anything-goes-bbs'),
                ],
                'related' => ['packet-stations', 'packet-forwarding', 'aprs-gateway', 'js8'],
            ],
            'js8-status' => [
                'title' => __('JS8 automatic replies and rig status', 'anything-goes-bbs'),
                'summary' => __('Check the driver on the selected port. JS8Call and JS8Modem have different diagnostics. JS8Net is receive only.', 'anything-goes-bbs'),
                'browser' => [
                    __('BBS AUTO and Respond to @ALLCALL default on. Set them per port to comply with local rules. Keep native automatic replies separate to avoid two responders. The per-requester cooldown defaults to 30 minutes on each port.', 'anything-goes-bbs'),
                    __('Receiving @ALLCALL does not guarantee a reply. QUERY CALL needs a target and a matching heard station. QUERY MSGS requires eligible mail. Incomplete reception alone does not establish a complete query.', 'anything-goes-bbs'),
                    __('For JS8Modem compare Worker Status with the console. Check sample age, last poll, connection attempts, failure streak and cleanup errors. Treat stale or missing PTT as unknown. Check the modem and Hamlib before retrying.', 'anything-goes-bbs'),
                    __('On the web, Utilities > Radio Tools > KISS monitor and ports opens Radio Ports and shows received JS8 frame observations for each connected port. The count starts at zero and resets when the worker restarts. A dash means no current matching worker status; it does not mean zero. Frames do not confirm mail delivery.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'GUIDE JS8' => __('Choose the actual port, regardless of its number.', 'anything-goes-bbs'),
                    'RIG STATUS' => __('Sysop console diagnostics. JS8Modem supplies RIG.GET_HEALTH when supported.', 'anything-goes-bbs'),
                    'HB STATUS' => __('Check heartbeat holds and response ownership.', 'anything-goes-bbs'),
                    'TXQUEUE' => __('Inspect pending requests before resending.', 'anything-goes-bbs'),
                ],
                'related' => ['js8', 'radio', 'security'],
            ],
            'staff' => [
                'title' => __('Sysop menu and delegation', 'anything-goes-bbs'),
                'summary' => __('The Sysop menu shows the tasks granted to your account. Delegation does not include mailbox oversight or worker control.', 'anything-goes-bbs'),
                'browser' => [
                    __('Observers inspect AX/IP health. Editors publish station news. Coordinators have both tasks. Ask a sysop for access.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'GUIDE HEALTH' => __('Read AX/IP counters as observer or coordinator.', 'anything-goes-bbs'),
                    'GUIDE PUBLISH' => __('Review news as editor or coordinator. Confirm with PUBLISH or cancel with /ABORT.', 'anything-goes-bbs'),
                ],
                'related' => ['terminal'],
            ],
            'chat' => [
                'title' => __('Chat and Convers', 'anything-goes-bbs'),
                'summary' => __('Choose Chat > Local Chat to stay on this BBS. Packet Chat can reach linked stations. Switching topics can change where messages go.', 'anything-goes-bbs'),
                'browser' => [
                    __('Mapped topics can exchange messages and presence with remote Convers channels. Check Chat links before posting. A directed message needs a unique online recipient. Use Messaging > Compose for an offline user.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'USERS' => __('See connected callers.', 'anything-goes-bbs'),
                    '/HELP, /LINKS, /B' => __('In chat list commands, inspect Convers peers or return to the node.', 'anything-goes-bbs'),
                    'CHAT [topic]' => __('Join the configured topic.', 'anything-goes-bbs'),
                ],
                'related' => ['packet-stations', 'mailbox'],
                'links' => [
                    'packet/chat/' => __('Open Packet Chat', 'anything-goes-bbs'),
                ],
            ],
            'packet-forwarding' => [
                'title' => __('Packet and VARA mailbox forwarding', 'anything-goes-bbs'),
                'summary' => __('Sysop scheduling, port selection and queue visibility.', 'anything-goes-bbs'),
                'browser' => [
                    __('Check the remote greeting and SID before adding BBS to a script. A direct Normal, B1 or B2 prompt can make that step redundant. Compare negotiated capabilities and the partner configuration. Check Packet Routes for independent pacing and the last outbound NODES per partner.', 'anything-goes-bbs'),
                    __('Sysops enable a forwarding partner and FBB blocked mode in Mail & Forwarding under Forwarding partners. Use C 1 XX9XXX for a direct AX/IP MAP, or C 3 XX9XXX for a configured, enabled and transmit-capable KISS, BPQtoAGW or VARA HF port with logical number 3. Use one command per line, followed by BBS if needed. XX9XXX is a remote placeholder.', 'anything-goes-bbs'),
                    __('Allowed times and TIMES script bands use the WordPress time zone. Set forward and reverse intervals and Request reverse as desired. Disable NET/ROM mailbox for direct RF ports. The selected worker runs the exchange and uses the same mail delivery queue. Port 2 and JS8 cannot be selected for FBB.', 'anything-goes-bbs'),
                    __('For a Port 1 MAP, Maintain link opts that peer into reconnect and idle AX.25 validation while Automatic link initiation is enabled. It defaults off. Direct FBB sessions may still disconnect; reconnect respects FBB and terminal reservations. Restart the AX/IP worker after saving.', 'anything-goes-bbs'),
                    __('Set the link bit rate under Forwarding partners. Use the next-message estimate before a poll, and use the active transfer counters to compare application size, link progress and the last mailbox confirmation.', 'anything-goes-bbs'),
                    __('Check the forwarding card for status and next poll, and the selected radio worker for diagnostics. Failed outbound exchanges defer all automatic attempts to that peer on that port for five minutes, without changing partner cards. SID failures report capability reasons; timeouts report the session phase in the journal. A modem connection alone does not establish message delivery. Known inbound BIDs are rejected without duplicate inserts; active reservations are deferred, and genuine reservation errors appear in the worker journal. VARA HF supports outbound calls and reverse pickup within those sessions; ordinary incoming terminal connections are unchanged.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'FWD QUEUE [call]' => __('Sysop: display pending routed mail and deliveries.', 'anything-goes-bbs'),
                    'FWD call NOW' => __('Sysop: request one immediate Port 1 poll, overriding the retry cooldown but not allowed times or link reservations. Scheduled RF uses the forwarding card.', 'anything-goes-bbs'),
                    'FWD call seconds / FWD call REV seconds' => __('Sysop: adjust forward and reverse intervals.', 'anything-goes-bbs'),
                ],
                'related' => ['radio', 'display', 'getting-started'],
            ],
            'aprs-gateway' => [
                'title' => __('APRS-IS gateway', 'anything-goes-bbs'),
                'summary' => __('RF message delivery, associated station positions and per-port downlink paths.', 'anything-goes-bbs'),
                'browser' => [
                    __('For personal APRS text select an enabled message port and an individual callsign. Check the heard list before relying on RF downlink.', 'anything-goes-bbs'),
                    __('Sysops select eligible receive and RF downlink ports in APRS settings. Only eligible messages to recently directly heard RF stations are gated; Internet-only positions are not broadcast.', 'anything-goes-bbs'),
                    __('Optionally enable associated sender position gating. After a message is accepted by the RF transport, the gateway uses recent compatible APRS-IS position history for the exact sender on that same port. Unchanged positions are suppressed for 30 minutes. The option defaults off and does not confirm reception.', 'anything-goes-bbs'),
                    __('Set a separate APRS-IS RF downlink digipeater path for each enabled radio port. Blank means direct; WIDE1-1 is an example. The path affects gated messages and their associated positions, not local station or weather beacons, messaging or Mail For notices.', 'anything-goes-bbs'),
                ],
                'related' => ['radio', 'delivery', 'getting-started'],
            ],
            'packet-personal' => [
                'title' => __('Packet Personal Mail', 'anything-goes-bbs'),
                'summary' => __('Read, compose, and reply to messages addressed to a callsign.', 'anything-goes-bbs'),
                'browser' => [
                    __('Choose Messaging > Combined Inbox > Packet Mail. The web Packet Mail reader includes attachments and pickup preferences. Choose All private mail for the combined view.', 'anything-goes-bbs'),
                    __('Select a message to read it and use Reply to answer. Check Sent or queued messages to see the status of outgoing mail.', 'anything-goes-bbs'),
                    __('For public RF mail, clear pickup and Home BBS. Choose Send Direct, Automatic Route or Send via Relay for MSG. For Deposit at Remote JS8 Mailbox, enter the mailbox station separately from the recipient. Only the body goes on air, up to 160 characters including attribution. Check JS8 Outbox for progress.', 'anything-goes-bbs'),
                    __('On the web, open JS8 group mail in Packet Mail to subscribe or unsubscribe. Both port approval and your opt-in are required. Group copies stay local even with RF pickup set to All.', 'anything-goes-bbs'),
                    __('For local JS8 pickup, enter XX9XXX@JS8 or check Store for JS8 Pickup. XX9XXX is a placeholder. The suffix checks the box. Clear the box to return to Packet. Leave Home BBS blank. Enter a subject and one line of up to 160 JS8 characters. The uppercase body is held for pickup with a message ID. No immediate RF or Packet forwarding occurs.', 'anything-goes-bbs'),
                    __('Authorized Internet mail senders may enter SMTP:recipient@example.org, leave Home BBS blank and select normal delivery. Attach up to three files totaling 1 MiB. Received Internet attachments are available only in your own message or through authenticated POP3S. Terminal SP SMTP: is text-only; Packet, JS8 and QWK do not transfer these attachment bytes.', 'anything-goes-bbs'),
                    __('When the sysop uses a shared provider mailbox, only mail mapped to your approved linked callsign is imported into your Personal Mail.', 'anything-goes-bbs'),
                    __('An approved terminal callsign receives Packet Personal Mail without a WordPress account. Enter BBS, then LP to list and RP n to read. With Permit Email use SRP n to reply or SP callsign to compose. Use SYSOPMAIL for local sysop replies. Enter a route only if you know the destination BBS or the sysop gives you one.', 'anything-goes-bbs'),
                    __('JS8 mail delivered to your callsign appears here too. The JS8 RF pickup setting controls which of your own messages can be transmitted in response to an RF query. The sysop controls whether the port offers pickup.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/personal/' => __('Open Packet Mail', 'anything-goes-bbs')],
                'commands' => ['BBS' => __('Open the Packet BBS.', 'anything-goes-bbs'),
                    'LP' => __('List Personal Mail.', 'anything-goes-bbs'),
                    'RP 123' => __('Read personal message 123 from the Packet BBS prompt.', 'anything-goes-bbs'),
                    'SP XX9XXX' => __('Compose a Personal Message for the specified callsign.', 'anything-goes-bbs'),
                    'SP SMTP:recipient@example.org' => __('Submit authorized Internet text mail; use browser Personal Mail or an email client for attachments.', 'anything-goes-bbs')],
                'related' => ['mailbox', 'delivery', 'packet-bulletins', 'js8'],
            ],
            'packet-bulletins' => [
                'title' => __('Packet Bulletins', 'anything-goes-bbs'),
                'summary' => __('Browse public Packet discussions, post, and follow up.', 'anything-goes-bbs'),
                'browser' => [
                    __('Choose Messaging > New Public Posts for scans. On the web, use Subscribe and Download on the Packet Bulletins list. GUIDE AREAS explains the graphical reader and FIND.', 'anything-goes-bbs'),
                    __('Open Messaging > Packet Bulletins. Select an area and a message. Use Show Unread to narrow a list or Mark All Read to clear its unread count.', 'anything-goes-bbs'),
                    __('Use the area compose action to start a bulletin. Use Reply on an existing bulletin for a public follow-up, or Reply to Sender for a private reply. Area permissions and moderation apply.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/bulletins/' => __('Open Packet Bulletins', 'anything-goes-bbs')],
                'commands' => ['BBS' => __('Open the Packet BBS.', 'anything-goes-bbs'),
                    'AREAS' => __('List bulletin areas.', 'anything-goes-bbs'),
                    'AREA <tag>' => __('Select a bulletin area by its tag.', 'anything-goes-bbs'),
                    'LB' => __('List bulletins.', 'anything-goes-bbs'),
                    'SR 123' => __('Compose a follow-up to bulletin 123 in the selected area.', 'anything-goes-bbs')],
                'related' => ['packet-personal', 'offline-mail', 'bbs-directory'],
            ],
            'bbs-directory' => [
                'title' => __('World BBS Directory', 'anything-goes-bbs'),
                'summary' => __('Search stations in the latest published F1OYP World BBS Listing.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open Utilities > BBS Directory. Search by callsign, country, or advertised listing details. Each BBS has one row with columns for its route, hostname or IP, port, software and city. Missing details are blank. Matching numbers identify alternate access entries within a row.', 'anything-goes-bbs'),
                    __('Software codes come from the original bulletin. Verify current access information with the station operator.', 'anything-goes-bbs'),
                    __('On upgrade, the directory starts with the newest valid F1OYP issue already received in the BBS bulletin area. Subsequent issues are published after sysop approval.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'BBSLIST <callsign or country> [page]' => __('At the Node or Packet BBS prompt in Web Terminal, SSH or ANSI Telnet, search the current published issue. Partial callsigns and country names work. For example, use BBSLIST F1OYP or BBSLIST United States. Add the page number shown for more results.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/bbs-directory/' => __('Open World BBS Directory', 'anything-goes-bbs')],
                'related' => ['packet-bulletins', 'packet-stations'],
            ],
            'fidonet' => [
                'title' => __('FidoNet NetMail and EchoMail', 'anything-goes-bbs'),
                'summary' => __('Use private FidoNet mail and public discussion areas.', 'anything-goes-bbs'),
                'browser' => [
                    __('Messaging > Combined Inbox > All private mail includes FTN alongside other services. At the Node prompt, FIDO opens network commands.', 'anything-goes-bbs'),
                    __('Choose Messaging > Combined Inbox > Netmail to read private messages. If Compose is available, enter the recipient name and FidoNet address, then the subject and body.', 'anything-goes-bbs'),
                    __('Open Messaging > Echomail Areas. Choose a network such as FidoNet (zone 1), HealthNet (zone 999), Local/Unassigned or All areas, then an area and a message. Names and visible networks depend on this station and your access. Use the area compose action to start a discussion, or Reply from within a message to continue it. Posting depends on verification and the area rules.', 'anything-goes-bbs'),
                ],
                'links' => ['netmail/' => __('Open NetMail', 'anything-goes-bbs'), 'echomail/?network=choose' => __('Choose an Echomail network', 'anything-goes-bbs')],
                'commands' => ['FIDO' => __('Open the FidoNet prompt.', 'anything-goes-bbs'),
                    'NETMAIL' => __('Select private NetMail from the FidoNet prompt.', 'anything-goes-bbs'),
                    'AREAS' => __('List EchoMail areas.', 'anything-goes-bbs'),
                    'AREA <tag>' => __('Select the EchoMail area.', 'anything-goes-bbs'),
                    'L' => __('List messages in the current mailbox or area.', 'anything-goes-bbs')],
                'related' => ['delivery', 'mailbox', 'getting-started', 'offline-mail'],
            ],
            'js8' => [
                'title' => __('JS8', 'anything-goes-bbs'),
                'summary' => __('Explore the Received Map, query a station, and pick up JS8 mail.', 'anything-goes-bbs'),
                'browser' => [
                    __('Use JS8 automatic replies and rig status below for @ALLCALL, cooldown and JS8Modem connection diagnostics.', 'anything-goes-bbs'),
                    __('Stations heard without a known grid appear as Grid Unknown when their receive activity is retained; map markers and distance require a valid grid. Open a station card to see recent activity, Send Query, and Send Message when available. Send Message supports directed text, MSG, and MSG TO:. Latest Transmission shows queueing, modem submission, and observed TX or ACK events for your last request. From a received station’s map pin, use View station to open its card. The pin popup shows the latest HEARING list from that station when available, including replies addressed to another station that the BBS overheard. Station activity can include decoded over-the-air mail and pickup requests.', 'anything-goes-bbs'),
                    __('Show Routes previews automatic paths and estimated transmissions. Green lines indicate direct, blue preferred relay and dashed orange alternate. All stations need visible positions to draw a path. Use Send Direct, Automatic Route or Send via Relay under Send Query or Send Message. Enter one approved preferred relay for manual routing.', 'anything-goes-bbs'),
                    __('On the web, open JS8 Outbox on the map or in Packet Mail to check your requests or cancel before submission. Use the same ID with TRACK in the Console. Sysops can review relay stations, current links, forwarding queue and delivery history in Ports & Radio.', 'anything-goes-bbs'),
                    __('After an individual JS8 MSG transmission completes, Personal Mail shows a sent copy marked Sent via JS8 (delivery unconfirmed). Direct copies use the Console message and recipient rules; the remote mailbox decides whether to accept a deposit. The copy is not forwarded by Packet or another mode. A possible ACK does not confirm delivery.', 'anything-goes-bbs'),
                    __('Use Send Query to select a port and command. Use a verified station match or enabled cross-callsign access on a connected transmit-enabled port. A queued request can still be waiting for transmission.', 'anything-goes-bbs'),
                    __('Read delivered JS8 messages in Packet Personal Mail. By default, only JS8-origin messages are eligible for RF pickup. You can opt into all eligible Personal Mail or turn RF pickup off. RF callers can hear the content sent over the air.', 'anything-goes-bbs'),
                    __('Use Show local times to display map and route timestamps in your browser time zone. Clear it to show UTC. The browser remembers your choice.', 'anything-goes-bbs'),
                    __('Use Show orange PSK Reporter pins to plot internet-reported receivers with a grid. The browser remembers your choice. Local RF pins are colored by band; purple marks the BBS station. Band filters apply to both local pins and orange PSK Reporter pins. Current radio bands follows connected JS8Call, JS8Net and JS8Modem ports with fresh dial information; unknown bands are not guessed.', 'anything-goes-bbs'),
                    __('Station cards and local RF and orange PSK Reporter map popups show approximate distance in miles and kilometers from the configured BBS Maidenhead grid to the reported station grid center. Distance is omitted when either grid is missing or invalid. All existing station fields and band filters remain.', 'anything-goes-bbs'),
                    __('Choose Heard within to filter station cards, activity, local pins, orange PSK Reporter pins and Who heard us? by time and band. Select 30 minutes or 1, 2, 6, 12 or 24 hours. Select Heard Groups to collapse or reopen it. The browser remembers both settings. Route lookup accepts a callsign and optional band, and shows evidence without transmitting or retuning. A station heard on several bands has separate observations; a shared grid pin lists all visible bands. A mismatching or unknown selected transmit band prompts a warning.', 'anything-goes-bbs'),
                    __('Sysops can enable the private Radio Activity Log per JS8 port in Ports & Radio under Radio ports. Inbound, outbound, overheard traffic, decoded content and radio events have independent options. WordPress administrators can filter, print and export the archive. The map and MON remain recent activity, not permanent logs. A TX request is not proof of transmission; only modem API observations are available.', 'anything-goes-bbs'),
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
                    'Cross-callsign transmissions' => __('Ports & Radio → JS8 cross-callsign transmissions defaults off. When enabled, all signed-in approved users with verified callsigns can send unless blocked. Enter one blocked WordPress ID or callsign per line. Blank permits all eligible users. The default is five attempts per user per hour. Web and terminal text and MSG include FROM XX9XXX AT KO4YAW. Queries use the station. Blocks cover both interfaces.', 'anything-goes-bbs'),
                    'Addressed replies' => __('With JS8 Mail enabled, ask for KO4YAW MSG TO:XX9XXX TEXT using the actual station and caller in place of the example and placeholder. Check Personal Mail. TRACK ID shows REPLIED for a unique match within 24 hours. No cross-callsign GET, groups, heartbeat or rig controls.', 'anything-goes-bbs'),
                    'OUTBOX / TRACK ID / CANCEL ID' => __('List your last ten recent or pending requests on this port. TRACK shows the next check, attempt count and UTC transmission history. Even with DEBUG OFF, your numbered Console sends show submission, observed start and completion with duration. TX COMPLETED describes local modem activity. JS8Modem reports unsupported_character or message_cannot_be_encoded_losslessly when the message cannot be encoded safely; correct the text before resubmitting. DELIVERY UNCONFIRMED means the outcome is unknown. A direct ACK has no request ID and is only a possible match. Cancel WAITING_ROUTE, WAITING_RADIO or ROUTE_SELECTED before submission begins. A relay ACK covers the first hop. A destination ACK follows the recorded path. Neither proves mailbox storage or reading.', 'anything-goes-bbs'),
                    'JS8 relay permissions and limits' => __('Sysops configure the JS8Call port under Ports & Radio. Enter one blocked relay callsign per line. A blank blacklist permits all stations for enabled roles and traffic. Incoming assessment stays passive until forwarding is enabled. Return ACKs require a second opt-in. Confirm BBS ownership and disable native relaying first. Automatic SEND, persistent outbound deposits and delayed inbound deposits are separate options. RIG STATUS shows the configured roles.', 'anything-goes-bbs'),
                    '@MYGROUP MESSAGE / @MYGROUP SNR?' => __('Send text or queries to a group from the JS8 Console with existing transmit permissions. Use up to eight letters/digits after @ (excluding supported slash separators, such as @GROUP/1). @ALLCALL text is supported. Group replies are live activity; use individual callsigns for MAILBOX and GET. Group heartbeat and relay commands are not supported.', 'anything-goes-bbs'),
                    '@MYGROUP MSG MESSAGE' => __('Send a group storage message once over RF. Subscribed JS8Call stations may store their own copy and send individual ACKs; delivery is not guaranteed. @ALLCALL is not an inbox destination in stock JS8Call.', 'anything-goes-bbs'),
                    'GROUPMAIL [@GROUP ON|OFF]' => __('List eligible groups or change your Personal Mail subscription. At the Node, prefix with JS8. Ask the sysop about the group rule and port subscription. Only complete group MSG traffic from allowed callsigns is eligible. RF identities are unverified.', 'anything-goes-bbs'),
                    'HEARDGROUPS [BAND] / HEARDGROUP @MYGROUP [BAND]' => __('Read passive heard group observations, including stations without grids. New group notifications appear in the console. The JS8 Map includes a band-filtered Heard Groups table. Senders are not proven group members. Discovering a group does not subscribe or transmit.', 'anything-goes-bbs'),
                    'GROUPS ADD @MYGROUP' => __('Sysop only: add a group without removing existing groups. The port card offers Subscribe. On JS8Modem it shows saved and heard groups together, with Subscribe or Unsubscribe in each eligible row. JS8Modem stores groups in the BBS per port; GROUPS REMOVE @MYGROUP removes one. JS8Call uses its native modem list. Discovery does not subscribe or transmit.', 'anything-goes-bbs'),
                    'Microblog Posts' => __('When enabled by the sysop, compatible ham-microblog POST messages are saved in the MICROBLOG Packet Bulletin area. Use BLOG HELP for posting and queries. Replies and third-party redistribution are separate opt-ins.', 'anything-goes-bbs'),
                    'BLOG REPOST ID' => __('Station sysops may repeat an allowed original group post once. In Ports & Radio choose Microblog redistribution, allowed authors, age, spacing and hourly and daily limits. Automatic mode considers only new posts. BLOG HOLD pauses reposts. BLOG ANNOUNCE is for local station posts.', 'anything-goes-bbs'),
                    'Directed receive protection' => __('Enabled by default, six configurable slots. Unrelated transmissions wait after queries or directed receive activity. Heartbeat replies with or without a mail offer leave the timer unchanged. RIG STATUS shows protection.', 'anything-goes-bbs'),
                    'Automatic Response Ownership' => __('Sysops choose a mode per JS8Call port in Ports & Radio. Confirmation saves separately from the selected mode. Conservative requires native AUTO off for BBS storage ACKs, pickup replies, heartbeat mail offers, standard queries and microblog replies. BBS managed permits AUTO on after confirming only the local callsign is allowlisted and native HB and HB ACK are off. JS8Call managed suppresses those BBS responses. The API cannot verify the allowlist. Use RIG STATUS to check the mode and modem settings.', 'anything-goes-bbs'),
                    'JS8 transmit queue and RX diagnostics' => __('Sysops can open Ports & Radio → JS8 routing and delivery → Forwarding Queue or use TXQUEUE [ID] on the selected Console port. TXQUEUE CANCEL ID cancels a numbered pending request. TXQUEUE HOLD pauses new BBS transmissions while deadlines continue. TXQUEUE RESUME leaves HALT and blog holds intact. RX STATUS shows protection and the eligible reply peer. RX BUFFERS shows incomplete assemblies without text; JS8Modem shows recent frame progress, not an authoritative live inventory. JS8Modem Console observations show available estimated frequency and decoded offset in Hz. DEBUG ON shows frames and modem reasons such as missing_slot; MON retains full observations. Recent polled dial and derived RF frequency are approximate; observations remain unverified. Mailbox exchanges precede heartbeats and forwarding gets regular turns.', 'anything-goes-bbs'),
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
                'related' => ['js8-status', 'security', 'packet-stations', 'packet-personal'],
            ],
            'packet-stations' => [
                'title' => __('Packet Stations and Chat', 'anything-goes-bbs'),
                'summary' => __('Find a Packet node or route, connect, and join chat.', 'anything-goes-bbs'),
                'browser' => [
                    __('Open Utilities for Nodes & Links, Routes, MHeard and White Pages. Use these views to identify a destination before connecting from the Node prompt.', 'anything-goes-bbs'),
                    __('Packet Routes lists connected peers first, then other peers by last heard time, with unheard peers last. Heard within 30 minutes includes accepted broadcasts and does not guarantee a connection. Last direction and NET/ROM evidence belong to the previous session. Node-Node can reflect an accepted NET/ROM frame or an acknowledged outbound NET/ROM frame.', 'anything-goes-bbs'),
                    __('Expand Outbound NODES for remaining fragments and estimated completion. Each AX/IP partner normally gets a fragment every five seconds. Route expiry risk flags a projected or completed broadcast lasting at least an hour. A completed local send does not establish reception.', 'anything-goes-bbs'),
                    __('Choose Chat > Local Chat for this BBS or Chat > Packet Chat for linked rooms. Select or enter a topic, then type your message.', 'anything-goes-bbs'),
                    __('If configured by the sysop, mapped topics exchange messages and presence with Convers channels. Chat links shows connection status; directed messages require an unambiguous online recipient.', 'anything-goes-bbs'),
                    __('Replace XX9XXX with the actual destination callsign.', 'anything-goes-bbs'),
                ],
                'links' => ['packet/nodes/' => __('Browse Packet Nodes', 'anything-goes-bbs'),
                    'packet/routes/' => __('Browse Packet Routes', 'anything-goes-bbs'), 'packet/chat/' => __('Open Packet Chat', 'anything-goes-bbs')],
                'commands' => ['NODES' => __('List nodes.', 'anything-goes-bbs'),
                    'GUIDE WP' => __('Search White Pages by name or callsign.', 'anything-goes-bbs'),
                    'ROUTES' => __('List routes available to the node.', 'anything-goes-bbs'),
                    'MHEARD <port>' => __('List recently heard stations on the selected port. JS8Call, JS8Net and JS8Modem show decoded source observations; callsigns are not authenticated.', 'anything-goes-bbs'),
                    'CONNECT XX9XXX' => __('Connect to the selected station using an available route.', 'anything-goes-bbs'),
                    '/DISCONNECT' => __('Leave a connected session and return to the Node.', 'anything-goes-bbs'),
                    'CHAT [topic]' => __('Join packet chat when enabled.', 'anything-goes-bbs')],
                'related' => ['chat', 'radio', 'getting-started', 'js8'],
            ],
            'files' => [
                'title' => __('Files', 'anything-goes-bbs'),
                'summary' => __('Browse areas, download files, and submit uploads.', 'anything-goes-bbs'),
                'browser' => [
                    __('Choose File Areas on the main menu. Use GUIDE FILE to search. Check your transfer protocol in Settings before a binary transfer.', 'anything-goes-bbs'),
                    __('Open File Areas > Browse areas when available. Open a folder in the File Directory. Select Name or Date to sort its files, and select the same heading again to reverse the order. Use File Directory to return to the folders. New since previous visit scans newly published files; Browse ZIP lists archive entries without extracting them.', 'anything-goes-bbs'),
                    __('If your account and the area allow uploads, use the Upload action and supply a description. Files awaiting approval remain private until approved. Verified binary Telnet callers can also upload a single file with YMODEM or ZMODEM.', 'anything-goes-bbs'),
                    __('Transit-only FidoNet file echo areas are not available in the caller catalog. Sysops configure downstream delivery, FileFix and replacement approval in WordPress File Settings; ordinary callers cannot manage network subscriptions.', 'anything-goes-bbs'),
                ],
                'links' => ['?caller_files=1' => __('Open Files', 'anything-goes-bbs')],
                'commands' => ['GUIDE FILE' => __('Search the file catalog.', 'anything-goes-bbs'),
                    'FILES' => __('On Web Terminal, SSH and Telnet, choose a folder by number or with arrows and Enter. SORT NAME and SORT DATE reverse the order when repeated. BACK returns to the directory.', 'anything-goes-bbs'),
                    'GET ID [YAPP]' => __('Download a published file on a connected AX.25 port with YAPP enabled. Start YAPP receive in your terminal. The port applies file size and estimated airtime limits.', 'anything-goes-bbs'),
                    'NEW [date]' => __('Scan since your previous Files visit, or use a publication date in YYYY-MM-DD format.', 'anything-goes-bbs'),
                    'BROWSE ID [page]' => __('List supported ZIP, TAR, 7z, RAR, ARJ and LZH archive contents without extracting files; additional formats require the optional server decoder.', 'anything-goes-bbs'),
                    'MARK ID / UNMARK ID' => __('Select or deselect files for a batch of up to 20.', 'anything-goes-bbs'),
                    'BATCH [LIST|CLEAR|YMODEM|ZMODEM]' => __('Review, clear or transfer the selection in one binary Telnet session.', 'anything-goes-bbs'),
                    'UPLOAD [YMODEM|ZMODEM] AREA-ID DESCRIPTION' => __('Send one file via YMODEM or ZMODEM over binary Telnet for sysop review.', 'anything-goes-bbs'),
                    'HELP' => __('Show the commands available in the Files menu. Use a compatible terminal client for binary transfers.', 'anything-goes-bbs')],
                'related' => ['terminal', 'doors', 'offline-mail'],
            ],
            'doors' => [
                'title' => __('Doors', 'anything-goes-bbs'),
                'summary' => __('Launch a game or utility configured by the sysop.', 'anything-goes-bbs'),
                'browser' => [
                    __('Choose Doors from the main menu. If a game is missing check caller permissions, client compatibility and available slots.', 'anything-goes-bbs'),
                    __('On the web, Utilities > Web Terminal opens a terminal session. Door availability depends on the terminal transport and the sysop configuration. Use Telnet or SSH for doors that require those transports.', 'anything-goes-bbs'),
                    __('Open Doors, select a listed program, and use its help or quit command. Confirmed native browser doors accept general printable and navigation keys and an 80×25 ANSI display subset. Ctrl+C, Ctrl+D, Ctrl+Z and other non-game control keys are blocked. Use the game’s quit command or Disconnect to end the session; use Telnet or SSH for incompatible doors.', 'anything-goes-bbs'),
                ],
                'links' => ['terminal/' => __('Open the browser terminal', 'anything-goes-bbs')],
                'commands' => ['DOORS' => __('List available doors from the Node prompt.', 'anything-goes-bbs'),
                    'LIST / PLAY number / BACK' => __('List available games, start one or return from the door menu.', 'anything-goes-bbs')],
                'related' => ['game', 'terminal', 'getting-started', 'files'],
            ],
            'game' => [
                'title' => __('Games', 'anything-goes-bbs'),
                'summary' => __('Choose a game for instructions. At the Node prompt, use the HELP GAME command shown for that title.', 'anything-goes-bbs'),
                'browser' => [
                    __('On the web, choose Main Menu > Doors, then Play beside a title. Quitting a web game returns you to the Games page. Browser-enabled doors open in Web Terminal. At the Node prompt enter GAME for the current list or GAME followed by a short name.', 'anything-goes-bbs'),
                ],
                'related' => ['doors', 'terminal'],
            ],
            'game-fleet' => [
                'title' => __('Signal Fleet', 'anything-goes-bbs'),
                'summary' => __('Play solo or with two to four callers. The same account shares matches across web, terminal and JS8.', 'anything-goes-bbs'),
                'browser' => [
                    __('Sign in with an approved account. Choose Main Menu > Doors > Play Signal Fleet on the web or enter GAME FLEET at the Node prompt.', 'anything-goes-bbs'),
                    __('Choose Play the computer or join an open game. Multiplayer games start when all seats fill.', 'anything-goes-bbs'),
                    __('Fire at a dot on an opponent’s board. The last fleet afloat wins. Each player gets two shots per game per UTC day.', 'anything-goes-bbs'),
                ],
                'links' => ['fleet/' => __('Open Signal Fleet', 'anything-goes-bbs')],
                'commands' => [
                    'GAME NEW SOLO' => __('Play the computer.', 'anything-goes-bbs'),
                    'GAME HELP' => __('List commands. Use GAME HELP PLAY for rules and board symbols.', 'anything-goes-bbs'),
                    'GAME HELP JS8' => __('Check callsign requirements, opt-in and radio examples.', 'anything-goes-bbs'),
                    'GAME NEW 2' => __('Start a two-player game. Use 3 or 4 for more seats.', 'anything-goes-bbs'),
                    'GAME OPEN' => __('Find games with open seats.', 'anything-goes-bbs'),
                    'GAME JOIN 42' => __('Join game 42. Replace 42 with the game number.', 'anything-goes-bbs'),
                    'GAME MINE' => __('List your saved matches.', 'anything-goes-bbs'),
                    'GAME STATUS 42' => __('Check the round, boards and shots left.', 'anything-goes-bbs'),
                    'GAME FIRE 42 R20261230 P2 B4' => __('Use the displayed game and round. Here the target is player 2, column B, row 4. Repeating the same shot costs no extra turn.', 'anything-goes-bbs'),
                ],
                'related' => ['game', 'doors', 'terminal', 'js8'],
            ],
            'offline-mail' => [
                'title' => __('Offline Mail (QWK/REP)', 'anything-goes-bbs'),
                'summary' => __('Read selected areas offline, optionally include private Personal Mail and FTN NetMail, and upload replies.', 'anything-goes-bbs'),
                'browser' => [
                    __('Choose Messaging > Offline Mail for QWK. Keep downloaded packets secure when including personal messages. Check the upload result before repeating a REP submission.', 'anything-goes-bbs'),
                    __('Choose areas on the Packet Bulletin or EchoMail listing using Subscribe and Download. Then open Messaging > Offline Mail to create a QWK packet.', 'anything-goes-bbs'),
                    __('Download the packet, confirm the saved download when prompted, and open it in a QWK reader. Save replies as a REP packet and upload it from Offline Mail. Normal area permissions and moderation still apply. Verified callers with approved callsigns can opt in to private Personal Mail and FTN NetMail (conference 0); replies use the existing owned message and original sender/address; new private messages use conference 0 without a reference and an explicit destination (callsign, CALL@route, CALL@JS8, SMTP with TO: email or FTN with ADDRESS: and TO: body lines). Normal permissions apply. Keep downloaded private packets confidential.', 'anything-goes-bbs'),
                ],
                'links' => ['?offline_mail=1' => __('Open Offline Mail', 'anything-goes-bbs')],
                'commands' => ['QWK HELP' => __('Show available offline mail commands.', 'anything-goes-bbs'),
                    'QWK DOWNLOAD' => __('Request a QWK download using your terminal client’s transfer support.', 'anything-goes-bbs'),
                    'QWK UPLOAD [YMODEM|ZMODEM]' => __('Upload one REP file from a binary Telnet client; other terminals use web transfer.', 'anything-goes-bbs'),
                    'QWK PRIVATE ON / OFF' => __('Include or exclude your private Personal Mail and FidoNet NetMail from QWK downloads.', 'anything-goes-bbs'),
                    'QWK WEB' => __('Get a browser transfer code when supported.', 'anything-goes-bbs')],
                'related' => ['delivery', 'packet-bulletins', 'fidonet'],
            ],
        ];
        if ($sysop) {
            $topics['sysop'] = [
                'title' => __('Sysop maintenance and review', 'anything-goes-bbs'),
                'summary' => __('Use the current prompt to select node, packet or FidoNet maintenance. Verify the target account before making changes.', 'anything-goes-bbs'),
                'browser' => [
                    __('Review Inbox or Sent with a WordPress ID, packet:ID or guest:CALL. Review is audited and preserves read state. Check the BBS flag before applying changes to a forwarding account.', 'anything-goes-bbs'),
                    __('In WordPress administration under Users & Security open Authentication & permissions. Load the scope before editing. A port denial takes priority. For emergency operations restrict users and ports, set expiry and check the audit history.', 'anything-goes-bbs'),
                ],
                'commands' => [
                    'SYSOP MENU / SYSOP HELP' => __('Display available actions in this context.', 'anything-goes-bbs'),
                    'SYSOP WORKERS' => __('Inspect worker status at the node.', 'anything-goes-bbs'),
                    'GUIDE USER / GUIDE FLAGS' => __('Look up a caller or edit flags. Review before APPLY.', 'anything-goes-bbs'),
                    'GUIDE REVIEW / GUIDE OUTREVIEW' => __('Read-only Inbox or Sent oversight.', 'anything-goes-bbs'),
                ],
                'related' => ['staff', 'security', 'packet-forwarding', 'js8-status', 'operations'],
            ];
            $topics['operations'] = [
                'title'=>__('Forwarding, RF and spool diagnostics', 'anything-goes-bbs'),
                'summary'=>__('Compare retained partner, routing and RF observations with current queue and worker status.', 'anything-goes-bbs'),
                'browser'=>[
                    __('In WordPress administration under Reports & Logs, filter Forwarding activity by peer to review AX/IP and NET/ROM history. Bulletin trace distinguishes the source partner from duplicate offers and downstream delivery. RF transmission history shows modem, socket and protocol evidence by port.', 'anything-goes-bbs'),
                    __('Dashboard spool and queue alerts flag growth, old staging files and stalled recovery. Follow the maintenance links to review existing records. Email requires the administrator digest to be enabled.', 'anything-goes-bbs'),
                    __('In Maintenance & Recovery, use Retention and cleanup to edit saved limits and preview eligible mail or worker files. Database diagnostics times named operations when enabled. Worker Status shows service resource samples and trends.', 'anything-goes-bbs'),
                ],
                'related'=>['sysop','packet-forwarding','radio'],
            ];
        }
        $topics['native'] = [
            'title' => __('Node and packet command reference', 'anything-goes-bbs'),
            'summary' => __('Type BBS at the node for packet mail. Entries marked pending are unavailable.', 'anything-goes-bbs'),
            'browser' => [
                __('Node commands', 'anything-goes-bbs') . ' — ' . CM_FIDO_Native_Help::NODE_HELP,
                __('HELP GAME at the Node prompt lists games and their guides.', 'anything-goes-bbs'),
                __('Packet BBS commands', 'anything-goes-bbs'),
                ...CM_FIDO_Native_Help::MAIL_HELP,
            ],
            'related' => ['terminal', 'commands', 'game', 'packet-personal', 'packet-bulletins'],
        ];
        // Index built-in commands and bundled menus only. Custom macros can contain private station data.
        $topics['commands'] = [
            'title' => __('Menu command index', 'anything-goes-bbs'),
            'summary' => __('Use the prompt in brackets. Access depends on your account and enabled services.', 'anything-goes-bbs'),
            'browser' => [__('At the node enter BBS for packet, FIDO for FidoNet or FILES for the file prompt. Use ? or HELP in the active service for its full syntax.', 'anything-goes-bbs')],
            'commands' => [
                '[node] HELP GAME' => __('List games and their help commands.', 'anything-goes-bbs'),
                '[node] GAME' => __('List available games.', 'anything-goes-bbs'),
                '[node] GAME FLEET' => __('Open Signal Fleet. Use HELP GAME FLEET for instructions.', 'anything-goes-bbs'),
            ],
            'related' => ['terminal', 'native', 'game', 'mailbox', 'staff'],
        ];
        // Follow actual submenu links. A command may be reached by several paths.
        $menus = CM_FIDO_Terminal_Guide::tree()['menus'];
        $pending = [['home', 'Main Menu']];
        $seen = [];
        while ($pending) {
            [$id,$path] = array_shift($pending);
            if (isset($seen[$id])) continue;
            $seen[$id] = true;
            foreach ($menus[$id]['entries'] as $entry) {
                if (!$sysop && $entry['access'] === 'sysop') continue;
                $destination = $path . ' > ' . $entry['label'];
                if ($entry['type'] === 'menu') {
                    $pending[] = [$entry['target'], $destination];
                } elseif ($entry['type'] === 'command') {
                    $command = '[' . $entry['context'] . '] ' . $entry['target'];
                    $topics['commands']['commands'][$command] ??= $destination;
                }
            }
        }
        self::addGames($topics);
        self::menuHelp($topics, $sysop);
        return $topics;
    }

    private static function menuHelp(array &$topics, bool $sysop): void
    {
        $common = [
            'File Areas > Browse areas, New files or Search files. Use Upload by area on the web or Upload in the terminal.',
            'Messaging > Combined Inbox > All private mail, Netmail, Packet Mail, JS8 or Other modes. For sent mail use Messaging > Sent & Queued.',
            'Messaging > Compose starts a message. Messaging > Mail Tools includes Drafts, Address book, trash and Subscriptions.',
            'Messaging > Echomail Areas > network > area. Use All areas to skip the network filter. Messaging > Packet Bulletins lists public packet areas.',
            'Messaging > New Public Posts scans for unread posts. Messaging > Offline Mail handles QWK downloads and REP replies.',
            'Doors lists games. Chat > Local Chat stays here. Chat > Packet Chat can reach linked stations.',
            'Utilities includes MHeard, Routes, Nodes & Links, BBS Directory, White Pages, Radio Tools and Station news.',
        ];
        $web = [
            'Use the parent link above a page to go back. The Inbox shortcut opens private mail. Settings, Help and Log Off are separate shortcuts.',
            'Utilities > Web Terminal opens a session. Utilities > Radio Tools includes JS8 map and console, APRS map and KISS monitor and ports.',
            'Help > User manual searches topics and commands. Help > Command reference lists terminal commands by prompt.',
        ];
        $terminal = [
            'MAIN opens the main or assigned menu. Enter a number or use arrows and Enter. BACK goes up one level. Use 0 in a standard submenu.',
            'HELP MENU explains the visible menu. MENU redraws it. MENU OFF hides menus. NODE returns from mail. BBS enters packet mail directly.',
            'Help > Online help topics lists guides. Use HELP SEARCH words or HELP commands. Settings > Display and prompts controls menus and encoding.',
            'Utilities > Radio Tools includes JS8 activity and JS8 console by port. Use PORTS for configured ports.',
        ];
        if ($sysop) {
            $web[] = 'Sysop opens User management, Mail queues, Forwarding, Station status and Maintenance.';
            $terminal[] = 'Sysop includes User management, Forwarding and mail, Worker status, Radio diagnostics and Maintenance.';
        }
        $topics['menus'] = [
            'title'=>'Menu guide', 'web_path'=>'Help > Menu guide', 'terminal_path'=>'Help > Menu guide',
            'summary'=>'Main Menu groups File Areas, Messaging, Doors, Chat and Utilities. Choices depend on access, enabled services and custom menus.',
            'browser'=>[...$web,...$common], 'terminal'=>[...$terminal,...$common],
            'related'=>['getting-started','terminal','commands','mailbox','game'],
        ];
        foreach (['getting-started','terminal','commands'] as $key) $topics[$key]['related'][] = 'menus';
        $paths = [
            'getting-started'=>['Help > User manual','Help > First-login tour'],
            'terminal'=>['Utilities > Web Terminal','Help > Getting around'],
            'display'=>['Settings','Settings > Display and prompts'],
            'mailbox'=>['Messaging > Combined Inbox'],
            'delivery'=>['Messaging > Compose'],
            'security'=>['Settings','Settings > Profile help'],
            'chat'=>['Chat > Local Chat or Packet Chat'],
            'radio'=>['Utilities > Radio Tools'],
            'js8-status'=>['Utilities > Radio Tools > JS8 map and console','Utilities > Radio Tools > JS8 activity'],
            'js8'=>['Utilities > Radio Tools > JS8 map and console','Utilities > Radio Tools > JS8 console by port'],
            'aprs-gateway'=>['Utilities > Radio Tools > APRS map','Messaging > Combined Inbox > Other modes > APRS messages'],
            'packet-personal'=>['Messaging > Combined Inbox > Packet Mail'],
            'packet-bulletins'=>['Messaging > Packet Bulletins'],
            'bbs-directory'=>['Utilities > BBS Directory'],
            'packet-stations'=>['Utilities > Nodes & Links'],
            'fidonet'=>['Messaging > Echomail Areas'],
            'files'=>['File Areas'],
            'doors'=>['Doors'],
            'game'=>['Doors'],
            'offline-mail'=>['Messaging > Offline Mail'],
            'commands'=>['Help > Command reference','Help > Online help topics'],
            'native'=>['Help > Command reference','Help > Node commands'],
        ];
        if ($sysop) {
            $paths['sysop'] = ['Sysop > User management'];
            $paths['operations'] = ['Sysop > Station status','Sysop > Worker status'];
            $paths['packet-forwarding'] = ['Sysop > Forwarding','Sysop > Forwarding and mail'];
        }
        foreach ($topics as $slug=>&$topic) {
            $pair = str_starts_with($slug,'game-') ? ['Doors'] : ($paths[$slug] ?? null);
            if (!$pair) continue;
            $topic['web_path'] = $pair[0];
            $topic['terminal_path'] = $pair[1] ?? $pair[0];
        }
        unset($topic);
    }

    private static function addGames(array &$topics): void
    {
        $games = ['fleet' => $topics['game-fleet']['title']];
        foreach (CM_FIDO_Door_Settings::settings() as $door) {
            if (!$door['enabled']) continue;
            $tic = $door['program'] === 'tic-tac-toe/play.php';
            $usurper = $door['driver'] === 'usurper';
            $title = $door['title'];
            $key = strtolower($door['shortname']);
            $games[$key] = $title;
            $mode = match ($door['mode']) {
                'ansi' => __('ANSI only', 'anything-goes-bbs'),
                'text' => __('plain text only', 'anything-goes-bbs'),
                default => __('ANSI or plain text', 'anything-goes-bbs'),
            };
            $browser = CM_FIDO_Door_Settings::browser_compatible($door);
            $access = $browser ? __('Telnet, SSH or Web Terminal', 'anything-goes-bbs') : __('Telnet or SSH', 'anything-goes-bbs');
            $steps = [
                /* translators: %s is the terminal game command. */
                sprintf(__('Choose Main Menu > Doors. Enter %s at the Node prompt, or enter GAME and select this title by number.', 'anything-goes-bbs'), 'GAME ' . $door['shortname']),
            ];
            if ($tic) {
                $steps[] = __('In Tic-Tac-Toe, press 1 for the computer or 2 to wait for another caller.', 'anything-goes-bbs');
                $steps[] = __('Pick squares with 1-9. Complete a row, column or diagonal to win.', 'anything-goes-bbs');
                $steps[] = __('Press M for the game menu or Q to return to Doors.', 'anything-goes-bbs');
            } elseif ($usurper) {
                $steps[] = __('Usurper Reborn: follow the character prompts to create or resume your adventurer. Use the town menu to equip your character, explore the dungeon and return to town to recover.', 'anything-goes-bbs');
                $steps[] = __('Follow the displayed menu keys. Password input stays hidden. Use the in-game exit option to return to Doors.', 'anything-goes-bbs');
            } else {
                $steps[] = __('Follow the program’s menu for controls. Use its own Quit or Exit option to return to Doors.', 'anything-goes-bbs');
            }
            if (!empty($door['help'])) $steps[] = $door['help'];
            $topics['game-' . $key] = [
                'title' => $title,
                /* translators: 1: connections, 2: display mode, 3: time limit. */
                'summary' => sprintf(__('%1$s, %2$s. Session limit in minutes: %3$d.', 'anything-goes-bbs'), $access, $mode, $door['minutes']),
                'browser' => $steps,
                'links' => $browser ? ['terminal/' => __('Open the browser terminal', 'anything-goes-bbs')] : [],
                'related' => ['game', 'doors', 'terminal'],
            ];
        }
        foreach ($games as $key => $title) {
            $command = 'HELP GAME ' . strtoupper($key);
            $topics['game']['links']["help/game-$key/"] = "$title - $command";
        }
    }

    public static function search(array $topics, string $query): array
    {
        if (trim($query) === '') return $topics;
        $terms = preg_split('/\s+/', trim(substr($query, 0, 100)));
        foreach ($topics as $slug => $topic) {
            $parts = [$slug, $topic['title'], $topic['summary'], ...$topic['browser'], ...($topic['terminal'] ?? []),
                $topic['web_path'] ?? '', $topic['terminal_path'] ?? ''];
            foreach (['commands', 'radio', 'links'] as $group) {
                foreach ($topic[$group] ?? [] as $key => $value) {
                    $parts[] = $key . ' ' . $value;
                }
            }
            $text = implode(' ', $parts);
            foreach ($terms as $term) {
                if (stripos($text, $term) === false) {
                    unset($topics[$slug]);
                    break;
                }
            }
        }
        return $topics;
    }

    /** Live help uses the authenticated caller passed by the interface. The manual is also used as an admin index. */
    public static function forCaller(bool $sysop, int $user, int $packet = 0): array
    {
        $topics = self::topics($sysop);
        $station = (array)get_option(CM_FIDO_Settings::OPTION_NAME, []);
        $packetEnabled = !empty($station['enable_packet_mail']);
        $js8 = $packetEnabled && (bool)CM_FIDO_JS8_Received::receivePorts();
        $files = CM_FIDO_Files::enabled();
        $disabled = [];
        foreach ([
            'Packet Station'=>[$packetEnabled, ['packet-stations','packet-personal','packet-bulletins','bbs-directory','packet-forwarding','radio']],
            'APRS'=>[CM_FIDO_APRS::enabled(), ['aprs-gateway']],
            'JS8'=>[$js8, ['js8','js8-status']],
            'Files'=>[$files, ['files']],
            'Packet Chat'=>[CM_FIDO_Packet_Chat::enabled(), ['chat']],
            'Doors'=>[(bool)array_filter(CM_FIDO_Door_Settings::settings(),static fn(array $door): bool => !empty($door['enabled'])), ['doors']],
        ] as $service=>[$enabled,$slugs]) {
            if ($enabled) continue;
            /* translators: %s is the name of the BBS service. */
            foreach ($slugs as $slug) $disabled[$slug] = sprintf(__('%s is disabled or has no configured port on this station.', 'anything-goes-bbs'), $service);
        }
        if (!$user && !$packet) $disabled['offline-mail'] = __('Sign in to use Offline Mail.', 'anything-goes-bbs');
        if (!CM_FIDO_Web_Terminal::enabled()) {
            foreach ($topics as &$topic) unset($topic['links']['terminal/']);
            unset($topic);
        }
        $policy = CM_FIDO_Mail_Policy::settings();
        $ports = CM_FIDO_KISS_Port_Settings::ports();
        $packetPorts = [1];
        foreach ($ports as $number=>$port) {
            if (!empty($port['enabled']) && empty($port['listen_only']) && in_array($port['driver'] ?? 'kiss', ['kiss','agw','vara'], true)) $packetPorts[] = (int)$number;
        }
        $modes = ['FTN'=>[0], 'Local'=>[0]];
        $isp = CM_FIDO_ISP_Settings::saved() ?? ['enabled'=>getenv('ISP_POP_HOST') || getenv('ISP_SMTP_HOST')];
        if ($packetEnabled) $modes['Packet'] = $packetPorts;
        if ($js8) $modes['JS8'] = array_keys(CM_FIDO_JS8_Received::receivePorts());
        if (CM_FIDO_APRS::enabled()) $modes['APRS'] = CM_FIDO_APRS::transmit_ports();
        if ($packetEnabled && !empty($isp['enabled'])) $modes['Internet'] = [0];
        $winlink = CM_FIDO_Winlink::settings();
        if (!empty($winlink['poll']) || !empty($winlink['outbound']) || !empty($winlink['gateway'])) $modes['Winlink'] = [0];
        if (CM_FIDO_QWKNet::mailConfigured()) $modes['QWKnet'] = [0];
        $verified = ($user || $packet) && CM_FIDO_Terminal_Callers::verified($user,$packet);
        $profile = $user ? CM_FIDO_Packet_Users::terminal_profile($user) : null;
        $packetProfile = $user ? $profile : ($packet && $verified ? (CM_FIDO_Terminal_Callers::packetSender($packet)['profile'] ?? null) : null);
        $aprsIdentity = ($user || $packet) && isset($modes['APRS']) ? CM_FIDO_APRS_Messages::identity($user,$user ? 0 : $packet) : '';
        $access = [];
        foreach ($modes as $mode=>$modePorts) {
            if ($mode === 'Local' && !$packet) continue;
            $sendPorts = match ($mode) {
                'JS8'=>array_keys(array_filter(CM_FIDO_JS8_Received::ports(), static fn(array $port): bool => empty($port['listen_only']))),
                'APRS'=>CM_FIDO_APRS::message_ports(),
                default=>$modePorts,
            };
            $receive = self::allowsOnPort('receive',$user,$mode,$modePorts ?: [0],$policy,$packet);
            $denied = match (true) {
                !$user && !$packet => __('sign in to send', 'anything-goes-bbs'),
                !$verified && $mode!=='Local' => __('caller approval is required to send', 'anything-goes-bbs'),
                $mode==='Packet' && empty($packetProfile->permit_email) => __('an approved callsign and Permit Email are required', 'anything-goes-bbs'),
                $mode==='JS8' && (!$packetProfile || !(class_exists(CM_FIDO_Services::class) ? CM_FIDO_Services::allows('js8',$user,$packet,!empty($packetProfile->permit_email)) : !empty($packetProfile->permit_email))) => __('an approved callsign and JS8 transmit permission are required', 'anything-goes-bbs'),
                $mode==='Internet' && !CM_FIDO_ISP_Mail::allowed($user,$user ? 0 : $packet) => __('the station must authorize this callsign for Internet mail', 'anything-goes-bbs'),
                $mode==='APRS' && !$aprsIdentity => __('an approved APRS identity is required', 'anything-goes-bbs'),
                $mode==='Winlink' && (empty($winlink['outbound']) || !$profile) => __('outbound Winlink and an authorized mailbox are required', 'anything-goes-bbs'),
                $mode==='QWKnet' && !CM_FIDO_QWKNet::hasAlias($user ?: 'packet:'.$packet) => __('a mapped QWKnet alias is required', 'anything-goes-bbs'),
                !$sendPorts => __('no transmit-capable message port is configured', 'anything-goes-bbs'),
                !self::allowsOnPort('send',$user,$mode,$sendPorts,$policy,$packet) => __('station policy blocks sending', 'anything-goes-bbs'),
                default=>'',
            };
            $access[] = $mode . ' — ' . ($receive ? __('receive permitted by policy', 'anything-goes-bbs') : __('receive blocked by station policy', 'anything-goes-bbs'))
                . '. ' . ($denied ?: __('send permitted by policy, subject to service and destination checks', 'anything-goes-bbs')) . '.';
        }
        if (($user || $packet) && !self::allowsOnPort('offline',$user,'',[0],$policy,$packet)) {
            $disabled['offline-mail'] = __('Station policy blocks offline mail for this account.', 'anything-goes-bbs');
        }
        if (!$user && !$packet && !isset($disabled['doors'])) $disabled['doors'] = __('Sign in to use terminal doors.', 'anything-goes-bbs');
        $topics['access'] = [
            'web_path'=>'Settings', 'terminal_path'=>'Settings > Profile help',
            'title'=>__('Service and mail access', 'anything-goes-bbs'),
            'summary'=>__('Check what is configured and why a mail mode may be unavailable for this account.', 'anything-goes-bbs'),
            'browser'=>$access,
            'related'=>['mailbox','delivery','security'],
        ];
        foreach (['mailbox','delivery','terminal'] as $slug) $topics[$slug]['related'][] = 'access';
        foreach ($disabled as $slug=>$reason) {
            $topics[$slug]['summary'] = $reason;
            $topics[$slug]['browser'] = [$reason];
            $topics[$slug]['unavailable'] = true;
            unset($topics[$slug]['links'], $topics[$slug]['commands'], $topics[$slug]['radio']);
        }
        foreach ($topics['commands']['commands'] as $command=>$description) {
            if ((!$packetEnabled && preg_match('/\] (?:BBS|BBSLIST|GUIDE (?:STATIONS|RADIO|FORWARD))\b/', $command))
                || (!$js8 && preg_match('/\] GUIDE JS8\b/', $command))
                || (!$files && preg_match('/\] (?:FILES|GUIDE FILE)\b/', $command))
                || (isset($disabled['offline-mail']) && preg_match('/\] QWK\b/', $command))
                || (isset($disabled['doors']) && preg_match('/\] DOORS\b/', $command))
                || (isset($disabled['chat']) && preg_match('/\] CHAT\b/', $command))) unset($topics['commands']['commands'][$command]);
        }
        return $topics;
    }

    private static function allowsOnPort(string $action,int $user,string $mode,array $ports,array $policy,int $packet=0): bool
    {
        foreach ($ports as $port) {
            if (CM_FIDO_Mail_Policy::allows($action,$user,$mode,(int)$port,$policy,$packet)) return true;
        }
        return false;
    }

    public static function terminal(string $argument, bool $sysop, ?int $user = null, int $packet = 0): string
    {
        $topics = $user === null ? self::topics($sysop) : self::forCaller($sysop,$user,$packet);
        [$slug, $rest] = array_pad(explode(' ', strtolower(trim($argument)), 2), 2, '');
        if ($slug === 'game' && trim($rest) !== '' && !ctype_digit(trim($rest))) {
            [$key, $rest] = array_pad(preg_split('/\s+/', trim($rest), 2), 2, '');
            $slug = 'game-' . $key;
            if (!isset($topics[$slug]) && in_array($key, ['tictactoe', 'usurper'], true)) {
                $id = CM_FIDO_Door_Settings::gameNames()[strtoupper($key)] ?? '';
                if ($id !== '') $slug = 'game-' . strtolower(CM_FIDO_Door_Settings::settings()[$id]['shortname']);
            }
            if (!isset($topics[$slug])) return 'Game not listed. Use HELP GAME.';
        }
        if ($slug === 'topics' || $slug === 'search') {
            $matches = self::search($topics, $slug === 'search' ? $rest : '');
            $lines = ['HELP topic | HELP SEARCH words | HELP MENU'];
            foreach ($matches as $id => $entry) {
                $lines[] = preg_replace('/^game-/', 'game ', $id) . ' - ' . $entry['title'] . (empty($entry['unavailable']) ? '' : ' (unavailable)');
            }
            if (!$matches) $lines[] = 'No matches. Try HELP TOPICS.';
            return implode("\n", $lines);
        }
        if (!isset($topics[$slug])) return 'Unknown topic. Use HELP TOPICS or HELP SEARCH words.';
        $topic = $topics[$slug];
        if ($slug === 'mailbox' && $rest === 'commands') {
            $lines = ['HELP mailbox - Guided mail and delivery rules. Direct replies and forwards submit immediately.'];
            foreach ($topic['commands'] as $command => $description) {
                if (str_starts_with($command, 'MAIL ')) $lines[] = $command . ' - ' . $description;
            }
            return implode("\n", $lines);
        }
        $lines = $topic['terminal'] ?? $topic['browser'];
        if ($slug === 'game') $lines = array_merge($lines, array_values($topic['links']));
        foreach (['commands', 'radio'] as $group) {
            foreach ($topic[$group] ?? [] as $command => $description) {
                $lines[] = ($group === 'radio' ? 'RF: ' : '') . $command . ' - ' . $description;
            }
        }
        // Bound each response even on text-only connections without a screen pager.
        $pages = array_chunk($lines, 6);
        $page = max(1, min(count($pages), (int)$rest));
        $topicName = $slug === 'game' || str_starts_with($slug, 'game-') ? strtoupper(preg_replace('/^game-/', 'game ', $slug)) : $slug;
        $next = $page < count($pages) ? "HELP $topicName " . ($page + 1) . ' for more. ' : '';
        return $topic['title'] . ' (' . $page . '/' . count($pages) . ")\n" . $topic['summary']
            . (isset($topic['terminal_path']) && empty($topic['unavailable']) ? "\nMain Menu > ".$topic['terminal_path'] : '')
            . "\n" . implode("\n", $pages[$page - 1]) . "\n" . $next . 'Related: HELP ' . implode(', HELP ', $topic['related']);
    }

    public static function sections(): array
    {
        return [
            'dashboard' => ['Station health summarizes workers, enabled radio ports, AX/IP heartbeat and delivery queues. Degraded identifies a reported failure; unknown means status cannot be verified. Follow each row to its diagnostic screen. Operational alerts are optional administrator email digests. WordPress cron samples every 15 minutes, using your queue threshold, recent failure window and minimum email interval. Compare the build with Worker Status after replacement.', 'sysop', 'getting-started'],
            'station' => ['Set station identity and enabled features first. Configuration consistency links to listener, modem, AX/IP MAP, FBB script, Netmail next hop and dependency findings. It checks saved values only. Check the caller entry page and terminal login before announcing access.', 'getting-started', 'terminal', 'display'],
            'users' => ['Verify the user callsign and BBS flag. Load the intended permission scope before saving. Check emergency expiry.', 'security', 'sysop', 'staff', 'display'],
            'ports' => ['Match the driver to the modem. On KISS, set the NET/ROM neighbours, QUALITY and a learned-route advertisement cap from 0 to 25. Zero advertises the home station only. Check receive activity and TX permission.', 'radio', 'js8-status', 'aprs-gateway'],
            'mail' => ['Delivery and forwarding queues show filterable records and totals. Use the row actions for eligible FTN retries, JS8 cancellations and file cancellations. Open controls for native recovery. Check the destination, route, partner schedule and negotiated capabilities before a recovery action.', 'mailbox', 'delivery', 'packet-forwarding', 'offline-mail'],
            'content' => ['Check caller access and transport requirements. Review monthly F1OYP directory changes in one diff. Approve All publishes the issue and Decline keeps the current directory.', 'files', 'doors', 'chat', 'packet-bulletins', 'bbs-directory'],
            'reports' => ['Compare worker health with the retained AX/IP partner and NET/ROM history in Forwarding activity. Open Bulletin trace for ingress, duplicate proposals and peer outcomes. Use RF transmission history for port and stage filters.', 'operations', 'radio', 'js8-status', 'packet-forwarding'],
            'maintenance' => ['Inspect claims in FBB Recovery and preview AX/IP spool selections in Packet Bulletin Quarantine. Use Retention and cleanup to preview database batches and worker files. Database diagnostics and Worker Status provide query timings and resource trends. Configuration backup compares saved settings before selective restore. Download a current backup before restoring and preserve unresolved mail and BID evidence.', 'operations', 'packet-forwarding', 'sysop'],
        ];
    }
}
