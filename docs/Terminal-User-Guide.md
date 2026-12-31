# Terminal User Guide

**Quick start**

From the node, type `MAIN` for the shared menu, `BBS` for packet mail or `FIDO` for FidoNet. Use `GUIDE IN` for the unified inbox, `GUIDE SENT` for sent mail and `NEWMAIL` for public areas. Type `NODE` to return from a native mail area. `B` at the node logs off.

A BBS or Expert user record starts at the prompt even with Normal help selected. A BBS flag leaves authentication in place. Automated partners can continue sending `BBS` without selecting a menu number. On RF and BPQ links use native commands.

See [Unified Personal Mail](Unified-Mail.md) for the MAIL command, Inbox and Sent Mail, mode selection and RF advisory.

Use this guide when connected to an Anything Goes BBS station. Type commands at the prompt and press Enter. Command names are case-insensitive. In the syntax below, square brackets mark optional arguments and words such as `tag` and `n` stand for values you supply.

## Connect and sign in

| Transport | How to connect |
| --- | --- |
| Web Terminal | Sign in to WordPress with an approved linked packet profile. Choose **Terminal** on the BBS home to open a new tab. Enter commands at the local node prompt and use **Disconnect**, `BYE`, or close the tab when finished. |
| Telnet | Use the host and TCPPORT supplied by the station operator. Sign in with a packet callsign, an approved linked WordPress username, or a terminal account username. Use the password for that account. |
| SSH | Use the host, SSH port, and key supplied by the operator. A mapped key opens the approved account. In the root-managed key entry, use `CM_FIDO_PACKET_USER_ID=packet:17` for terminal caller 17. A bare number still selects a WordPress user. An unmapped key opens the guest menu. |
| Interactive AX/IP | Connect to the station callsign using your packet client. Follow the station's login prompts when offered. |
| BPQTermTCP | Use the station's FBBPORT in BPQTermTCP or QtTermTCP and sign in with your packet credentials. Use the client's Monitor menu for the Port 1 trace. |

SSH encrypts the connection. Telnet and BPQTermTCP send credentials in cleartext. For server setup, see [Port 2 terminal services](../README.md#port-2-terminal-services) and [interactive login over AX/IP](../README.md#interactive-login-over-axip).

In the web terminal, press Enter to send the command line and Ctrl-Z to end a draft when the menu supports it. It uses your existing WordPress sign-in. See [Web Terminal setup](INSTALL.md#optional-web-terminal) for station configuration.

## Find help

On Web Terminal, SSH or ANSI Telnet, use **Help and commands → Online help topics** or enter commands directly. Expert and BBS accounts can request help without changing their saved display settings. Help examples use logical port numbers. Check `PORTS` for your station.

| Where you are | What to type |
| --- | --- |
| Node | `HELP TOPICS` lists the manual. `HELP SEARCH @ALLCALL` finds matching articles. `HELP js8-status` opens one. |
| Long topic | Follow the next page command, for example `HELP js8 2`. Use `HELP commands` for the bundled menu index and `HELP native` for node and packet commands. |
| Current menu | `HELP MENU` lists choices. `GUIDE HELP` explains navigation. Use `?` or `HELP` for native commands. |
| Personal mail | `HELP mailbox` explains guided use. `MAIL HELP` shows direct commands. Use `HELP delivery` for addresses or `HELP security` for RF access. |
| Packet or FidoNet | `?` lists commands. Use `GUIDE AREAS` for subscriptions, `QWK HELP` for offline mail or `NODE` to return. |
| Files or Doors | `HELP` explains the active service. Use `BACK` before looking up another topic. |
| Chat | Use `/HELP` or `/LINKS`. Use `/B` to return. Plain text goes to the chat topic. |
| JS8 | Use `JS8 HELP` at the node or `HELP` inside the console. Use `EXIT` before opening the manual. |
| Staff | `HELP staff` describes delegation. Sysops can also use `HELP sysop` and context-specific `SYSOP HELP`. |

Finish a draft or cancel it with `/ABORT` before requesting help. During a remote connection, commands go to the remote station. RF and BPQ callers retain the native references.

## Main menu

Web Terminal, SSH and ANSI Telnet share one menu. Type a number and press Enter, or move with the arrows and press Enter. Numbers follow the choices actually available to your account. For scripts, use commands. **Type `BBS` at the node prompt or any main-menu submenu to enter packet mail directly.** The single letter `B` at the node still signs off.

| Choice | What you can do |
| --- | --- |
| File Areas | Browse, search, list new files, upload by area or review your downloads. |
| Messaging | Use Combined Inbox, Compose, Sent & Queued, New Public Posts, Echomail Areas, Packet Bulletins, Offline Mail and Mail Tools. |
| Doors | Choose an available game. Direct commands such as `GAME FLEET` still work. |
| Chat | Local Chat stays on this BBS. Packet Chat and other topics can reach linked stations. |
| Utilities | Find stations, routes, nodes, links, White Pages, radio tools and station news. The browser also offers Web Terminal when available. |

Choose **Messaging → Echomail Areas** and select a network or **All areas**. Saving subscriptions and QWK choices in a filtered list applies to that network only. In the native FIDO prompt use `AREAS` for the full list, `AREAS ZONE 999` for HealthNet or `AREAS MORE` for the next page.

Use **Combined Inbox** for quick access. Settings, Help, authorized Sysop tasks and Log Off remain available from the main menu. `SYSOP MENU` opens user management and station tools for administrators. For scripts keep the full `BBS` keyword. The short commands `B`, `I`, `M` and `S` keep their native meanings.

In graphical submenus, press Left Arrow or Esc, or select the visible **Back to previous menu** entry. The Back choice appears first in long lists, including Caller Settings. `BACK` also returns from the selection menu. Use `MAIN` or `MENU ROOT` to return home, and `HELP MENU` to see current choices. Use `NODE` from a mail area. Finish or cancel a draft, exit a game or chat, or disconnect a remote link before navigating. In a native graphical message list, `FIND text` moves to the next matching sender or subject among loaded rows and wraps around. Page down to load more.

### Guided personal mail

1. Choose Personal mail and Inbox, or enter `GUIDE IN`. Use `GUIDE SENT` for outgoing mail. Search either folder with `GUIDE SEARCH` or `GUIDE FINDOUT`. The mailbox shows the same permission-aware Unread Inbox and Pending delivery indicators as the web view. The Inbox indicator shows unread items out of all visible Inbox items, and Pending delivery shows queued, active, and deferred sent records. Each row includes the delivery mode, peer, subject and date. An asterisk identifies unread mail.
2. Enter a row number. Use `N` and `P` within the page, Enter to list again, and Enter at the list to leave. Use the arrow keys to scroll long ANSI results. Type `TRASH` on the open message or `RESTORE` from its deleted folder.
3. Choose `R` on received mail, `F` to forward, or `GUIDE WRITE` to start fresh. Press Enter to keep the original port and mode when allowed. A forward requires a destination. To originate Packet, JS8 or APRS mail, enter a port first. The station checks permissions again on send.
4. Type the message, then `/EX` on its own line. Check the destination and mode before typing `SEND` in uppercase. Use `/ABORT` to discard. A failed delivery never switches modes automatically. Drafts are local to this session.

Amateur radio transmissions are public and may be monitored. You are responsible for what you transmit. The reminder does not block a message based on personal content.

## Terminal display

New callers start in Normal mode with menus and automatic display selection. If a custom menu is assigned only to other callers, the standard guide opens when enabled. Pending callers can check their application status from that guide. On a basic terminal, enter a menu number and press Enter. Type `MAIN` to return to the guide.

The Web Terminal uses UTF-8. Interactive SSH assumes UTF-8 unless the terminal reports `dumb` or `unknown`. Telnet checks terminal type, window size and binary support. For VT100, VT102, screen, tmux, Linux and rxvt clients it also offers UTF-8 negotiation when the type leaves the encoding unclear. If detection is inconclusive the BBS uses plain text. Automatic detection runs on connection and does not save a preference.

After signing in over Telnet, SSH, or the web terminal, use `DISPLAY` to see the active mode and the available choices.

| Command | Use |
| --- | --- |
| `DISPLAY ASCII` (alias `DISPLAY TEXT`) | Plain text for basic terminals. |
| `DISPLAY ANSI` (alias `DISPLAY CP437`) | ANSI graphics, with CP437 bytes for classic ANSI-BBS Telnet clients such as SyncTERM (BINARY in both directions). SSH, browser terminals and Telnet clients advertising XTERM or VT220 use UTF-8 to avoid corrupt borders. |
| `DISPLAY UTF8` | ANSI menus with UTF-8 text for a modern SSH terminal or the web terminal. The browser renders its display in Unicode. |

The BBS saves the choice per signed-in account and connection type. The graphical menus use an 80×25 fallback and adapt to the reported terminal size. On SSH, request an interactive PTY if your client does not allocate one by default.

In Normal help mode, detected ANSI terminals open the Main Menu at the node and the matching native menus in Packet BBS and FidoNet. Selecting another graphical display mode redraws the current menu in the compatible encoding. DISPLAY TEXT shows native commands for the current context. An explicit MENU OFF remains in effect when the display mode changes. Each menu shows its location at the top. The menus stay active as you move between screens. Choose **Text commands** (or enter `MENU OFF`) to switch to command-only mode for the rest of that connection. Enter `MENU` to switch back. Use `/B` in Chat to return to the Node menu. Choose **Log off** at the bottom of the Main Menu to end the session.

FidoNet opens in **NetMail**. Type the complete menu number (including 10, 11 and higher) and press Enter, or move the highlight with Up and Down and press Enter. Menus with only nine or fewer entries also accept an immediate single-digit shortcut. In **Bulletin areas** and **Echomail areas**, use Up, Down, Page Up, and Page Down, then press Enter to select an area. Area lists show one name with Unread and Total counts when space permits. Narrow screens show an unread marker. Longer area lists provide a **Next page of areas** choice. Use `L` to list messages in the selected area. Typed commands such as `AREA tag` and `R n` still work. In the web terminal, leave the command field empty to use the navigation keys and press Enter after typing a menu number.

In menu mode, **List messages** opens the ANSI reader for NetMail, Packet Bulletins, Personal Mail, or the selected Echomail area. Use arrows or Page Up/Page Down to select a row, Enter to read it, and Esc to return to the same row. An asterisk marks unread mail. On terminals at least 68 columns wide, Echomail and Packet bulletin lists align the message number, unread status, sender, UTC date and time, and subject under column headings; narrower screens use the compact list. Lists open in the default reader view saved in **Caller Settings**. Use `U` to switch between All messages and Unread only and enter `L` to refresh the current filter. The list keeps its order and membership while you read. Older rows load as you move down.

Inside a message, use Up and Down to scroll one line, Page Up and Page Down to scroll a page, and Space to page down in an ANSI terminal client. Use Left or `P` for the previous message, Right or `N` for the next message, and `H` to toggle stored transport headers. `R` opens the reply editor when you have permission. In a packet bulletin, **R** opens a private reply to the sender. Enter `SR n` from the Packet BBS prompt to post a public follow-up. In the browser ANSI reader, press the keys directly, including Space to page down. The browser returns to line entry when you leave the reader or start writing a reply. Plain profiles and command-only sessions keep their existing mail commands.

## Custom navigation

If your sysop assigns a custom menu tree, the Node prompt shows its starting menu in ANSI or native text (RF remains text). Enter the displayed number or letter shortcut, or use arrow keys and Enter in graphical mode. `BACK` returns to the parent, `MENU ROOT` returns to your assigned root, `HELP MENU` lists the current entries and their help, and `MENU OFF` returns to direct commands. `MENU` reopens the menu. Typing an existing command still uses its original permissions; hidden entries do not grant or revoke access. Built-in BBS, FidoNet, Files and Doors screens keep their original navigation. Expert help and command-only preferences suppress automatic menus.

## Doors and active games

On the BBS home page, choose **Games**. **Play Signal Fleet** opens your saved games and lobby. For a browser-enabled door, choose **Play** beside its title to start it directly in Web Terminal. Use the game’s quit command or select **Exit to Games** to return to the web list. Games opened from a regular terminal session still return to that terminal. The **How to play** link opens each game’s guide. If a game requires Telnet or SSH, its card shows the command to use there.

At the Node prompt, type `GAME` to list games available on your connection. On Telnet, SSH and Web Terminal this opens the numbered Doors menu. Choose a number, or type `NODE` to return. On connected packet and VARA sessions the list stays at the Node prompt. Type `GAME FLEET` to open Signal Fleet directly without starting a match.

Open **Games** in the BBS User Manual or type `HELP GAME` at the Node prompt. The directory lists Signal Fleet and the station’s enabled doors. Select a title on the web or type the command printed beside it. Use the page number shown for more entries.

| Node command | Guide |
| --- | --- |
| `HELP GAME FLEET` | Signal Fleet, including solo and multiplayer commands |
| `HELP GAME TICTACTOE` | Tic-Tac-Toe controls when enabled |
| `HELP GAME USURPER` | Usurper Reborn character and menu help when enabled |

To skip the list, enter `GAME TICTACTOE`, `GAME USURPER` or `GAME` followed by the short name shown beside a game. These shortcuts work at the Node and Doors prompts. For example, if the list shows `Space Race (GAME RACE-1)`, type `GAME RACE-1` to play or `HELP GAME RACE-1` for instructions. Names are case-insensitive.

Other doors have their own help commands. Check the individual guide for connection, display mode and time limits. The station directory can include games that require a different connection or display. Use `DOORS` on Telnet, SSH or the Web Terminal to check your current choices.

**Without a graphical menu:** At the Node prompt in Telnet or SSH, type `DOORS` (plural) and press Enter. The station displays a numbered list of available games. At the `DOORS>` prompt, type `LIST` or `L` and press Enter to show the list again. Type a game number from that list to play.

Games and their numbers vary by station and by display mode. Use the number in your current list. If you have an ANSI Node menu, you can also choose **Doors**.

| At the `DOORS>` prompt | What it does |
| --- | --- |
| `LIST` or `L` | Show or refresh the list of active doors. |
| Game number or `PLAY n` | Launch the game with that number. For example, enter `PLAY 2` to launch game 2. In ANSI mode, you can also highlight a game with the arrow keys and press Enter. |
| `NODE` or `BACK` | Return to the Node prompt. |
| `BYE`, `QUIT`, or `Q` | Log off from the Doors menu. |

```text
Node command: DOORS
DOORS> LIST
DOORS> PLAY 1
```

The catalog shows games enabled by the station for your current ANSI or plain-text display mode. Door access requires an approved account. In the browser terminal, choose **Doors** or enter `DOORS` from the Node prompt. The bundled Tic-Tac-Toe door appears when the sysop enables **Browser Door Access** on its existing card. Other compatible native doors appear only when the sysop enables and confirms browser access for them. General browser doors accept printable keys, Enter, Backspace, Tab, Escape, arrow keys and other navigation keys. The browser provides an 80×25 ANSI display subset, not a general-purpose terminal emulator. If a door does not display or accept input correctly, disconnect and use Telnet or SSH. Once a game opens, press its game keys directly. Quit from inside a game to clear the terminal before returning to Doors. **Disconnect** ends the browser terminal and releases the door slot.

Ctrl+C, Ctrl+D, Ctrl+Z, Ctrl+\\ and other non-game control keys are blocked while a door is active. Use the game's own Quit/Exit command or disconnect the terminal; ordinary editing and navigation keys remain available. A disconnected SSH or Telnet client returns to the caller's local environment, not the BBS host shell.

Anything Goes BBS echoes input at recognized Usurper prompts, including the English character-name and menu-choice prompts. Passwords and unrecognized prompts keep input hidden.

In **Tic-Tac-Toe**, press **1** to play the computer or **2** to wait for
another caller. During a game, press **1–9** to choose a square, **M** to return
to the game menu, or **Q** to quit to Doors. ANSI callers get a colored board.
Plain-text callers use the same numbered squares on an ASCII board.

### Signal Fleet

Play the computer or play with two to four callers on a 5×5 grid with three automatically placed ships. Each player gets two shots per match per UTC day. Results resolve together when everyone has finished or the UTC day ends. Unused shots expire. The computer picks shots from its own shot history. If all surviving fleets go down in one round, the match is a draw.

Choose **Games → Signal Fleet** in the BBS User Manual or enter `HELP GAME FLEET` at the Node prompt. Use `HELP GAME FLEET 2` for multiplayer and firing examples. Expand **How to play Signal Fleet** in the web lobby or any match for instructions. Open **Games → Play Signal Fleet** from the WordPress BBS home or from **Doors** on Telnet, SSH, or the browser terminal. The following commands also work at the Node prompt over an approved connected AX/IP, AX.25, BPQTermTCP, or VARA HF session. A linked account can switch modes in the same game.

| Command | Action |
| --- | --- |
| `GAME FLEET`, `GAME ?` or `GAME HELP` | Show commands and examples. |
| `GAME HELP PLAY` | Explain the board, shot limits, round timing and retries. |
| `GAME HELP JS8` | Show opt-in instructions and directed radio examples. |
| `GAME NEW SOLO` | Start a game against the computer. |
| `GAME NEW 2` | Open a two-player game. Use `3` or `4` for a larger group. |
| `GAME OPEN` / `GAME MINE` | Find open games or your saved games. |
| `GAME JOIN 42` | Join game 42. Play starts when all seats are filled. |
| `GAME STATUS 42` | Show boards, the current round, and remaining shots. |
| `GAME FIRE 42 R20261230 B4` | Fire at B4 in the displayed round. With more than two players, enter the target before the square, for example `... P3 B4`. |

In **Door Settings**, a sysop can enable directed JS8 game requests. The caller enables **JS8 play** on the game page or enters `GAME RF ON` in a signed-in session with an approved callsign. `GAME RF OFF` revokes RF access. Use a transmit-enabled JS8Call or JS8Modem port with **Auto Reply to Queries** enabled and the station's normal automatic-response controls satisfied.

Send `KO4YAW MSG GAME FLEET STATUS 42` over JS8, replacing `KO4YAW` with the BBS callsign. Start a solo game with `MSG GAME FLEET NEW SOLO A17`, or a multiplayer lobby with `MSG GAME FLEET NEW 2 A17`. Pick a fresh request ID for each new game and repeat that ID if you have to retry. Use the same round, target, and coordinate to retry a shot. `MSG GAME FLEET BOARD 42 P2` recovers player 2's grid as five rows of five characters separated by slashes. A reply begins `MSG GAME-RESULT FLEET`. Results and shot coordinates are public on RF, and a decoded callsign does not prove who is transmitting. Hidden fleet positions stay on the BBS.

## Chat display

ANSI Chat shows the active topic above a scrolling transcript, with colored callsigns and a separate `CHAT>` input line. Incoming messages leave your unfinished line intact. Use `/C` to toggle callsign colors and `/B` to return to the Node menu. The **Plain ASCII** profile uses the original Chat layout.

## Apply for a terminal account

If the sysop enables terminal applications, enter `NEW` at the Telnet login prompt. Follow the prompts for your full name, username, email, ZIP or postal code, QTH, and password. Press Enter to skip email, callsign or Home BBS. Confirm the password to save the application, then sign in with the username and password you chose. Enter `/ABORT` to cancel. Telnet carries credentials in cleartext. Interactive AX/IP displays an HTTPS application link.

Enter `STATUS` at the node prompt to see the approval state. While pending you can use `FIDO` to read enabled echomail areas and your own netmail, and `BBS` to read enabled bulletin areas and your own local personal mail. In BBS, use `SP SYSOP` to send a private local message. Read sysop replies with `LP` and `RP n`. Pending accounts cannot post or forward mail, enter Chat, or connect to other stations.

On the web BBS home, **Contact Sysop** opens a private local conversation. Sysops read and answer these messages under **Anything Goes BBS → Users & Security → Caller directory → Terminal callers**. If a sysop links your terminal account to a WordPress account, both logins remain available and use the same account approval and SYSOP conversation. In the terminal BBS, `SYSOPMAIL` lists that conversation's SYSOP replies and `SYSOPMAIL n` reads one. A verified caller without an approved callsign can post to subscribed echomail groups and send FidoNet netmail. Posting Packet bulletins or sending Packet Personal Mail also requires the corresponding Packet profile permissions.

Approval enables normal FidoNet terminal access. Linked Chat requires an approved callsign. With an approved terminal callsign and **Permit Email**, enter `BBS` and use `SP callsign[@route]` to send packet personal mail. With **Allow sending bulletins**, select `AREA tag` and enter `SB` to post if the station permits it. These commands do not require a WordPress account. Incoming Packet Personal Mail belongs to the approved caller record. With an approved callsign, enter `LP` to list it and `RP n` to read message n, even with a bulletin area selected. With **Permit Email**, enter `SRP n`, type your reply and finish with `/EX`. Use `SYSOPMAIL` and `SYSOPMAIL n` for local correspondence with the sysop.

The combined inbox (`MAIL IN`), the BBS reader and private QWK pickup share read state. `K n` moves a packet message to trash and `KM` moves read packet mail. In `MAIL TRASH`, find the full ID and use `MAIL RESTORE ip123` to restore that item. Read and trash actions preserve the packet and its BID.

The sysop can set mail policy for terminal caller 17 with the scope `packet:17`, or `packet:17:Packet` for Packet mail alone. Use the caller record number shown on the identity card. A separate WordPress user with the same number has a different inbox. Callsign changes do not transfer old mail to another caller. Previously unmapped packets remain unassigned for sysop review.

For QWKnet, the peer's `private_users` entry may map an alias to the string `packet:17` for a verified terminal caller. Existing numeric mappings still select WordPress users. Internet mail still requires station authorization and provider routing. JS8 and APRS still require station and port permissions. Use `SETTINGS NOTIFY` to check notification preferences.

### Account security and recovery

Use a protected connection. Plain Telnet exposes anything you type or receive, including passwords and recovery codes. Enter `ACCOUNT` at the Node prompt for numbered choices or use the commands below. Enter `/ABORT` to cancel. These features are unavailable over packet radio. SSH still uses its configured key.

| Command | Action |
| --- | --- |
| `SETTINGS` | Check personal information, menus and display preferences. |
| `PASSWD` or `ACCOUNT CHANGE` | Enter your current terminal password and the replacement twice. A shared password changes both logins. |
| `ACCOUNT VERIFY` | Request a code by email. Use your application address if you supplied one. |
| `ACCOUNT EMAIL` | Confirm the same address using the code within ten minutes. |
| `ACCOUNT ACTIVATE` | After email verification, enter your current terminal password. Choose and confirm a different WordPress web password. Your terminal password stays unchanged. |
| `ACCOUNT SHARE` | Choose one new password for both logins. An existing pair requires both current passwords. |
| `ACCOUNT CODES` | Generate five emergency codes. Keep them offline and private. A new set replaces the old set. |

Interactive terminals with server echo show stars while you type a password. Backspace corrects an entry. Long entries cycle through the space available. After Enter, the mask has a fixed width. Web Terminal uses your browser’s password masking. Masking protects the display only.

The sysop sets the minimum password length for registration, activation, password changes, sharing and recovery. The terminal prompt shows the current minimum. Use up to 72 letters and digits, including uppercase, lowercase and a number. A pending terminal applicant can use `ACCOUNT CODES` after signing in. Sharing is optional and unavailable to privileged callers and stations.

If locked out, type `FORGOT` at the Telnet login prompt and enter your username. Then type `RESET` at the login prompt and enter your username, the emailed code and your new password twice. No browser is required. You can also use `RESET` with a private sysop-issued code or emergency code. Use `/FORGOT` and `/RESET` if an existing username matches a command. Temporary sysop codes last 15 minutes. Emergency codes expire after one year. A successful password change or reset cancels old codes, so generate a fresh set.

### Manage a caller

Open **Sysop → User management** and search by login, name or callsign. Select one record to review access, edit profile details, approve an application or check related WordPress and packet records. The BBS and SYSOP flags grant no WordPress administrator role. A callsign is optional for ordinary use.

For a caller without email, verify identity independently and select **Issue temporary code** on an eligible record. Deliver it privately. The caller chooses the new password. See the [account migration procedure](development/Shared-accounts.md) for conflict handling, archive details and rollback.

## Find your way around

```mermaid
flowchart TD
    Node["Node prompt"] -->|BBS| Inbox["Packet personal mail"]
    Inbox -->|AREA tag| Bulletin["Packet bulletins"]
    Node -->|FIDO| Netmail["FidoNet netmail"]
    Netmail -->|AREA tag| Echo["FidoNet echomail"]
    Node -->|CONNECT| Remote["Remote station"]
    Node -->|CHAT| Chat["Packet Chat"]
```

Use `?` or `HELP` for help in the current menu. In BBS, `AREA -` returns to packet personal mail. In FIDO, `NETMAIL` returns to private netmail. From either mail menu, `NODE` returns to the node prompt and `BYE` or `QUIT` closes the local session. While connected to a remote station, use `/DISCONNECT` to return locally.

## Node commands

| Command | What it does |
| --- | --- |
| `?`, `HELP`, `H` | Show node command help. |
| `FILES` | Open the caller file catalog if enabled and available on this connection. |
| `INFO`, `I` | Show the station's information text. |
| `PORTS [port]`, `P [port]` | List configured ports or show a single port. Port 1 is AX/IP, Port 2 is the terminal service, and configured radio ports start at 3 and can use KISS or BPQtoAGW. |
| `VERSION`, `V` | On Web Terminal, SSH and Telnet, show the running BBS version and build identity. Compare it with the BBS page footer after an update. RF and BPQ retain the short version response. |
| `USERS`, `U` | Show active authenticated terminal users by callsign and transport. Requires an authenticated packet identity. |
| `NODES`, `N` | Show known NET/ROM destinations by alias with callsign, quality, and next hop. |
| `NODES C` | Sort destinations by callsign. |
| `NODES call-or-alias` | Filter by callsign or alias. An exact filter also shows known alternate neighbors. Use `*` or `?` for wildcard matches. |
| `NODES VIA neighbor` | Show destinations reachable via the specified neighbor. |
| `LINKS [peer or 1]`, `L [peer or 1]` | Show connected Port 1 links, with direction and link type. Supply a peer to filter the list. |
| `ROUTES [peer or 1]`, `R [peer or 1]` | Show Port 1 neighbor routes, quality, routed node count, and link state. |
| `ROUTES V [1]` | Show the route list with counts of received NODES broadcasts. |
| `STATS`, `S` | Summarize Port 1 peers, connected links, known nodes, accepted frames, and transmitted information frames. |
| `MHEARD port [pattern]`, `MH port [pattern]`, `M port [pattern]` | Show time elapsed since a station was last heard, as days, hours, minutes, and seconds. |
| `MHU port [pattern]` | Show the last-heard time in UTC. Both heard commands require a port with MHEARD enabled and accept `*` and `?`. Port 1 tracks heard packet stations. Port 2 tracks authenticated terminal callsigns and transports. Radio ports, including JS8Call, JS8Net and JS8Modem, show recent stations from their persistent per-port logs. JS8 source calls are decoded observations, not authenticated identities; slash callsign patterns are accepted on JS8 ports. |
| `MON port [port ...]` | Over Telnet, SSH, or the web terminal, monitor multiple ports with a command such as `MON 3 4 5 6`. AX/IP, KISS, and BPQtoAGW show AX.25 frame headers. VARA shows modem events such as busy, signal reports, PTT state, buffer counts, connections, disconnects, and faults. Every record shows UTC and the port number. ANSI mode colors records by port. The feed pauses in BBS, FIDO, or a remote connection. |
| `MON TRACE port peer [PAYLOAD]` | Sysop only. Follow one local AX/IP, KISS or BPQtoAGW peer's connection requests, confirmations, repeated sequences, reset and disconnect frames. `PAYLOAD` shows captured hex prefixes when the sysop has armed capture for that port and peer. End with `MON OFF`. |
| `MON OFF`, `MON 0` | Stop monitoring and restore the full terminal. |
| `CLR` | Clear the screen from a local command prompt and redraw the current prompt or a fresh menu. On legacy packet terminals, screen clearing depends on form-feed support. |
| `CONNECT [port] callsign-or-alias` | With no port, use Port 1 and its callsign or alias lookup. Specify an enabled transmit-capable radio port and an exact callsign for a direct AX.25 connection. `C`, `CON`, and `NC` use the same handler. Use `/DISCONNECT` to cancel or return. |
| `UNPROTO port [destination[,digipeaters]]` | Send unconnected UI frames on a radio port where UNPROTO transmission is enabled. |
| `CONNECT CMS` | Open the configured Winlink CMS gateway from an authenticated Telnet session with a callsign. |
| `STATUS` | Show whether your terminal account application is pending or approved. |
| `DOORS` | Open the door catalog and show active games. At `DOORS>`, use `LIST` or `L` to refresh. See [Doors and active games](#doors-and-active-games). |
| `DISPLAY [TEXT\|ANSI\|UTF8]` | Show or set your terminal display mode. ASCII and CP437 remain accepted aliases. |
| `MENU`, `MENU OFF` | Open the assigned menu or switch to typed commands. |
| `MENU ROOT`, `BACK`, `HELP MENU` | In an assigned custom Node menu, return to its root, go up one menu, or view entry help. |
| `BBS` | Enter packet personal mail and bulletins. |
| `CHAT [topic]` | Join Packet Chat after signing in. With no topic, start in General. |
| `FIDO` | Enter FidoNet private netmail and echomail. A guest is prompted to sign in. |
| `BYE`, `QUIT`, `B`, `Q` | End the local session. |

For Winlink over AX.25, use the station’s configured RMS application callsign from an authorized MAP peer. See the [Winlink user guide](Winlink-User-and-Sysop-Guide.md#system-gateway-and-ax25-rms).

An approved packet callsign is required for `NODES`, `LINKS`, `ROUTES`, `STATS`, `MHEARD`, `MHU`, `MON`, and `CONNECT`. The link and route displays depend on the current Port 1 status. The monitor shows AX.25 frame headers and lengths or VARA modem events. VARA monitoring works in Listen only mode. Mail and terminal payloads are excluded.

## Radio ports and monitoring

KISS and BPQtoAGW (AGWPE TCP) use the same terminal commands and logical port numbers. The sysop selects the driver on the port card under **Anything Goes BBS → Ports & Radio → Radio ports**.

In ANSI mode, `MON` keeps its own pane below local menus and message readers. `CLR` redraws both panes. Doors, binary downloads, and remote terminal connections temporarily use the full screen. The monitor keeps its selected ports and recent activity when you return.

For a configured Port 4, use `PORTS 4` for modem status, `MHEARD 4` for elapsed heard times, or `MHU 4 KO4*` to filter the recent log and show UTC timestamps. On Telnet or SSH, use `MON 4` to watch that port, `MON 3 4 5` to watch three ports in one session, or `MON OFF` to stop.

Use `CONNECT 4 CALLSIGN` for a direct radio connection from the station's configured **NODECALL**. The modem must be connected, and **Listen only** must be off. Listen-only ports still provide MHEARD and monitoring. The MHEARD view shows the latest matching records from the recent part of the log. The history in each per-port JSONL file follows the shared log retention setting. For the web view, open **Packet Station → KISS Ports** and select a port.

If the station operator enables UNPROTO transmission, `UNPROTO 4` uses Port 4's saved destination and path. `UNPROTO 4 FBB,KO4YAW-1` uses the specified destination and digipeater instead. Wait for the UNPROTO prompt, then type a line and press Enter to queue a UI frame. Each line must fit the port's PACLEN with its carriage return. Enter `/EX` or press Ctrl-Z to return to the node. Listen-only ports do not offer UNPROTO.

## Packet Chat

After signing in, enter `CHAT` at the node prompt to join **General**, or enter a topic directly, such as `CHAT Colorado`. Approved terminal callers with callsigns, imported BPQ callers and linked callers can use chat. An SSH guest session must sign in through an authenticated entry point before using chat.

At the `CHAT>` prompt, type a message and press Enter to send it to the current topic. New messages can arrive while you wait at the prompt. Signed-in WordPress users share the conversation at `/cm-fido/packet/chat/` and can scroll up to read earlier messages. The web Chat page leaves Chat after 15 minutes without caller input. Background polling and incoming messages do not extend that timer. Select **Rejoin Chat** to return without signing into WordPress again.

| Command | Action |
| --- | --- |
| `/H`, `/?`, `/HELP` | Show chat commands. |
| `/U` / `/WHO` | List online users in the current topic or across all topics. |
| `/P`, `/LINKS` | Show Chat peers, direction, transport, handshake stage, and last failure. |
| `/K` | Show known remote Chat nodes and the peer serving each node. |
| `/N [name]` / `/Q [QTH]` | Show or set your Chat name and QTH. The name is a single word. Linked peers receive these fields with your Chat presence. |
| `/T [topic]` | List active topics or join the named topic. |
| `/S CALL text`, `/MSG CALL text` | Send a direct message to an online callsign. |
| `/History minutes` | Show up to 150 recent messages for the last 1–60 minutes. |
| `/A`, `/C`, `/E` | Toggle join alerts, ANSI color on Telnet, or display of your own messages. |
| `/ShowNames`, `/Time` | Toggle online profile names or UTC timestamps on Chat messages. |
| `/UTF-8`, `/Auto`, `/Codepage CPnnnn` | Switch UTF-8 and legacy display modes, toggle detection of legacy input, or select the legacy code page. Legacy conversion requires PHP iconv. |
| `/Keepalive` | Toggle terminal keepalive text every ten idle minutes. |
| `/B` | Return to the node prompt. |
| `/QUIT` | Disconnect. |

For example, enter `/T Colorado` to switch topics, then `/U` to see who is there. Enter `/S CALL text` to send to an online callsign. Direct messages are marked **[Direct]** and are visible in chat to the sender and recipient. Messages addressed to linked BPQ callsigns travel through the BPQ chat network. If the sysop configures Convers, mapped Chat topics also exchange messages and presence with the corresponding Convers channels. Use `/P` to inspect link status. Convers directed messages require an unambiguous online callsign.

Chat display preferences apply to the current terminal session. If an administrator configures a separate Port 1 Chat callsign, connect to it and complete the terminal login to enter Chat directly. See the [Packet Chat setup guide](INSTALL.md#6-set-up-packet-chat) for station configuration.

## BBS — packet personal mail and bulletins

Enter `BBS` from the node prompt. A new session starts in personal mail. An approved terminal callsign can use the packet inbox and compose commands according to its permissions. Bulletin numbers belong to the selected area. The WordPress list can show a different order because it sorts by message date. Use the area and message number shown on the web page to read the same bulletin with `R n`. Use the personal-mail variants to work with your inbox while a bulletin area remains selected.

| Command | What it does |
| --- | --- |
| `?`, `HELP` | Show BBS help. Some BPQ-style entries are listed as pending. |
| `AREAS`, `AREAS MORE` | List enabled bulletin area tags. In ANSI menu mode, use `AREAS MORE` for the next page. |
| `AREA` | Show the selected bulletin area or personal-mail context. |
| `AREA tag` | Select an enabled bulletin area. |
| `AREA -` | Return to personal mail. |
| `L [n or first-last]`, `LR [n or first-last]` | List messages in the current inbox or area. `L` shows highest message number first and `LR` shows lowest first. |
| `LL n` | Show the listing row for a message in the current inbox or area. |
| `LM`, `LP`, `LMP` | List personal messages regardless of the selected area. Each accepts an optional number or range. |
| `LB [n or first-last]` | List bulletins in the selected area. |
| `R n`, `RP n` | Read a message in the current context with `R` or read a personal message with `RP`. |
| `S` | Start a personal message or a bulletin according to the current selection. The personal form accepts the same optional address as `SP`. The bulletin form accepts the same optional route as `SB`. |
| `SP [CALL[@ROUTE]]` | Compose packet personal mail. If no address is supplied, the terminal prompts for one. Supply a base callsign for new personal mail. |
| `SB [@ROUTE]` | Compose a bulletin in the selected area. |
| `SR n [@ROUTE]` | In a bulletin area, open a quoted public follow-up to bulletin `n`. In the Personal Mail inbox, reply to a personal message. |
| `SRP n [@ROUTE]` | Reply to Personal Mail from any Packet BBS area. |
| `REPLY n [@ROUTE]` | Reply privately to a bulletin’s sender. In the ANSI bulletin reader, press **R**. Requires **Permit Email**. |
| `BBSLIST callsign or country [page]` | Search the published F1OYP World BBS Directory by full or partial callsign or country. Also works from the Node prompt. |
| `WP name`, `WP callsign` | Search White Pages by full or partial name or callsign. Shows up to 50 numbered matches with callsign, name, and Home BBS. |
| `SWP line` | Start a packet personal-mail draft to a result from your latest `WP` search. The callsign and Home BBS are filled in. Requires **Permit Email**. |
| `K n` / `KM` | Hide one message or all read messages from your own Packet Personal Mail inbox. Select `AREA -` first. |
| `N [name]`, `Q [location]`, `ZIP [postal code]` | View or update your caller profile. `NAME` and `QTH` are accepted aliases. |
| `HOMEBBS` | Show your Home BBS. Use `HOMEBBS callsign` to change it. |
| `CMSPASS` | Show where to set your Winlink credential. Enter or update it in your WordPress Packet profile. |
| `POLLRMS` | Show whether Winlink polling is enabled for your callsign and the last result, if available. This command displays general status; detailed sanitized proposal errors and opt-in ordered server-notice indicators appear in sysop manual polling command output. |
| `INFO` | Show station information. |
| `A` | Clear pending BBS output. |
| `X` | Toggle Expert help for this session. Expert suppresses automatic menus but MENU and HELP remain available. |
| `NODE` | Return to the node prompt. |
| `B`, `BYE`, `QUIT` | Log off. |

For a public follow-up, select the area with `AREA tag`, then enter `SR n`. The terminal displays the original bulletin as a quote. Type your response and use `/EX` or Ctrl-Z to post it, with the quote below your reply. Include an explicit route such as `SR n @WW` to set the follow-up’s distribution. For a private reply from a bulletin, use `REPLY n` or ANSI **R**. When the sender’s stored address lacks a route, Anything Goes BBS can use the originating `R:` line for the private reply. The terminal adds the original bulletin below your response at send time when reply quoting is enabled. Enter `/NOQUOTE` on its own line to remove the quote from either draft while keeping your response. Enter `/ABORT` to discard the draft.

Sending personal mail requires **Permit Email**. Posting bulletins requires **Allow Sending Bulls**, an enabled area, and bulletin posting enabled in Packet Mail settings. Terminal-native BBS accounts use `SP SYSOP` for local correspondence and `LP` and `RP n` to read replies.

### World BBS Directory

On Web Terminal, SSH, or ANSI Telnet, enter `BBSLIST F1OYP` to search by callsign or `BBSLIST United States` to search by country. When a search has more results, enter the command shown at the bottom, such as `BBSLIST United States 2`. In the guided Main Menu, **People and chat → World BBS Directory** shows the syntax. The search uses the same published issue as **Packet Station → World BBS Directory** on the website. The web table shows Callsign, Country, BBS route, Hostname or IP, Port, Software and City. A station has one row, with blank cells for missing details and matching numbers for alternate access entries. Scroll inside the table on small screens.

## FIDO — FidoNet netmail and echomail

Enter `FIDO` from the node prompt. It opens your private netmail inbox. An approved packet identity can use its own FidoNet mailbox without a linked WordPress account. An account linked to WordPress shares mailbox and echomail state with the site.

| Command | What it does |
| --- | --- |
| `?`, `HELP` | Show FIDO help. |
| `NETMAIL` | Select the private inbox and restart the listing at its newest messages. |
| `AREAS`, `AREAS MORE` | List enabled echomail areas and show your subscriptions. Use `AREAS MORE` for the next page. |
| `AREA tag` | Select an enabled echomail area and restart its listing. |
| `SUBSCRIBE`, `UNSUBSCRIBE` | Change your subscription to the selected area. |
| `L` | List the next 20 messages in the current inbox or echomail area. An asterisk marks unread echomail. |
| `R n` | Read a message using the number shown by `L` in the current context. Reading an echomail post updates its read state. |
| `S` | Compose private netmail or post to the selected echomail area. |
| `REPLY n` | Start a reply to a message in the current inbox or area. |
| `NODE` | Return to the node prompt. |
| `BYE`, `QUIT` | Log off. |

For new netmail, enter the recipient's FTN address, name, subject, and message text. The terminal asks for your full name on first send if your mailbox identity has no sender name. Netmail uses the station's configured FTN origin and normal outbound routing. To post or reply in echomail, subscribe to the area first. The area's moderation rules apply.

## Enter and submit a draft

These controls apply in both BBS and FIDO.

| Control | What it does |
| --- | --- |
| `/EX` on its own line or **Ctrl-Z** in the message body | Submit the draft. |
| `/ABORT` on its own line | Discard the draft and return to the mail prompt. |

The draft body accepts UTF-8 and is limited to 16,000 bytes. If delivery status comes back as unknown, check the outbox before resending.

## Sysop commands

Enter `SYSOP MENU` for the Sysop menu on the shared menu. See [staff permissions, caller review and rollback](Web-Sysop-Guide.md#shared-terminal-navigation). Use `SYSOP HELP` in the relevant command environment for native maintenance syntax.

Use an approved linked WordPress packet profile with the `manage_options` capability for terminal sysop access. In ANSI mode, choose **Sysop** from the Node, Packet BBS, or FidoNet menu, or enter `SYSOP MENU`. Enter `SYSOP HELP` in those contexts for the corresponding command list.

| Menu | Command | What it does |
| --- | --- | --- |
| Node | `BEACON port [ID\|POSITION\|WEATHER\|MAIL]` | List enabled RF beacon types on a KISS or BPQtoAGW port, or request the selected type immediately. The port must be connected and transmit-enabled. |
| Node, BBS, FIDO | `SYSOP WORKERS` | Show service and timer states, PIDs, last starts, automatic restarts, trigger times, host uptime, and disk space. In ANSI mode, choose **Sysop → Worker status**. |
| BBS | `FWD HELP` | Show live forwarding controls. `FWD` lists partners and `FWD call` shows one partner’s settings. |
| BBS | `EU callsign [+FLAG -FLAG]`, `EDITUSER callsign [+FLAG -FLAG]` | View or edit supported flags for an approved linked packet user. For example, `EU N0ABC +EMAIL -HOLD`. The `SYSOP` flag is a packet profile flag. Terminal sysop access uses the linked WordPress account’s capability. |
| FIDO | `QUEUE`, `QUEUE MORE` | Show queued or undelivered netmail by ID, destination, status, age, and last error when available. Use `QUEUE MORE` for the next page. The view provides delivery metadata. |
| FIDO | `ALL` | Open all locally stored netmail, including unassigned messages. |
| FIDO | `MB login`, `MB #id`, `MB @callsign` | Open a selected WordPress or approved packet mailbox. For example, `MB alice`, `MB #42`, or `MB @N0ABC`. |

In either sysop mailbox view, use `L` to list the next 20 messages and `R n` to read a message. These views are read-only. `NETMAIL` returns to your own inbox.

Supported `EU` flags include `BBS`, `PMS`, `EXPERT`, `EMAIL`, `BULLETINS`, `HOLD`, `EXC`, `RMS`, and `SYSOP`. The aliases `EXP`, `PERSONAL`, and `EXCLUDED` are also accepted.

### Chat maintenance

| Command | What it does |
| --- | --- |
| `/SYSOP` | Show Chat maintenance help from the `CHAT>` prompt. |
| `/F` | Retry eligible idle outbound BPQ Chat links on enabled, running MAPs. Use `/P` to view peer status and `/K` to view known Chat nodes. |

### Live forwarding

| Command | What it does |
| --- | --- |
| `FWD QUEUE [call]` | Show outstanding routed Personal, NTS, and per-partner bulletin deliveries by partner and state. |
| `FWD call NOW` | Request one immediate Port 1 FBB cycle using the saved connect script. Bypasses automatic failure cooldown once, not allowed times or link reservations. Includes reverse polling when enabled. |
| `FWD call seconds` / `FWD call REV seconds` | Save the forwarding or reverse polling interval, from 60 to 604800 seconds. |
| `FWD call +EN -RE +SE` | Set any combination of forwarding enable (EN), reverse polling (RE), and send new mail without waiting for the poll timer (SE). Use plus to enable and minus to disable each flag. |

For example, `FWD N2NOV REV 1200` saves a 20-minute reverse polling interval.
The worker reloads saved partner settings within 60 seconds. A poll request
bypasses the interval timers and honors the saved time window, MAP availability,
and busy links. It expires after five minutes if a session cannot start.
Use `NODE`, then `SYSOP STATUS` to see whether the worker accepted the request.
Check **Mail & Forwarding → Forwarding partners** for the resulting session and transfer status. Failed outbound sessions pause automatic attempts to the affected peer on that port for five minutes; the card shows the cooldown and next scheduled eligibility. Scheduled RF FBB uses the card's initial `C port callsign`, Allowed times, and saved poll intervals on KISS, BPQtoAGW or VARA HF. `FWD QUEUE`, interval and flag controls apply to all partners; `FWD call NOW` remains a Port 1 control. Incoming known BIDs are rejected as duplicates, active reservations deferred; a real BID reservation problem is retryable and appears in the worker journal (`packet_fbb_bid_reservation_error`).

### BBS maintenance

| Command | What it does |
| --- | --- |
| `DOHOUSEKEEPING` | Run one batch of configured mail and queue retention. Responds `Not Enabled` until database housekeeping is enabled. Review totals in Packet Report. |
| `EXPORT number filename` | Export a bulletin from the selected `AREA` to a new BPQ text file. |
| `IMPORT filename` | Import BPQ `SB` bulletins into existing enabled areas. The import preserves the BID and bypasses duplicate BIDs. Archive imports are local and do not forward automatically. |
| `REROUTEMSGS` | Re-evaluate the pending packet outbox and bulletin delivery routes. |
| `SETNEXTMESSAGENUMBER [area] number` | Advance an enabled area's next bulletin number. Omitting the area uses the selected `AREA`. |
| `SHOWRMSPOLL` | List imported accounts flagged for Poll RMS. For your own configured Winlink polling status, use `POLLRMS` in the BBS. |
| `UH ALL` / `UH id [id ...]` | Release held outbound messages or partner deliveries by outgoing queue ID. An explicit FBB refusal (`FS R` or `FS E`) places the affected delivery on hold. |

Archive filenames are resolved within the sysop exchange directory, which defaults to `/var/lib/cm-fido-packet/exchange`. Use regular files of up to 1 MiB. `EXPORT` refuses an existing filename. `IMPORT` accepts up to 50 bulletins per file.

### Node maintenance

Enter `SYSOP` from the Node prompt for syntax. Use `SYSOP STATUS` to see whether a Port 1 action is pending or to view its latest result. On the host, run [`scripts/fido-worker-status.sh`](../scripts/fido-worker-status.sh) to check systemd units, timer schedules, uptime, and disk space.

At the node prompt, an authorized sysop can enter `RESTART AXIP` to restart Port 1 and reload saved MAPs. See the [installation guide](INSTALL.md#restart-the-axip-worker-from-the-terminal).

| Command | What it does |
| --- | --- |
| `MHEARD port CLEAR` | Clear the terminal heard list for an enabled port. Historical logs remain available. |
| `LINKS RESET` | Ask Port 1 to disconnect idle MAP links. Active forwarding, terminal sessions, and pending AX.25 transmissions are skipped. |
| `NODES ADD [alias:]call quality neighbour 1` | Add a live NET/ROM node via an enabled Port 1 MAP neighbour. Supply a quality from 1 to 255. |
| `NODES DEL call` | Remove a live node. Later advertisements can teach the route again. |
| `ROUTES call 1 quality` | Override the live quality of a Port 1 MAP neighbour. Quality 0 suppresses its learned candidates. |
| `POLLNODES 1` | Send a NET/ROM NODES poll to active Port 1 MAPs with broadcast enabled. |
| `SENDNODES 1` | Schedule an immediate NODES advertisement using the normal per-peer fragmentation and pacing. |
| `STOPPORT 1` / `STARTPORT 1` | Pause or resume Port 1 packet traffic. Stopping clears the affected live links and learned routes. The worker remains running so it can accept a start request. |
| `STOPROUTE 1 call` / `STARTROUTE 1 call` | Suspend or resume traffic for an enabled Port 1 MAP neighbor. This affects all packet traffic using the MAP, including mail and chat. |
| `QUALITY 1 0-255` | Set the Port 1 default NET/ROM quality. Explicit neighbor quality overrides still apply. Zero disables NODES broadcasts and polls. |
| `FRACK 1 100-60000` / `RETRIES 1 0-20` | Change Port 1 AX.25 retry timing in milliseconds and the retry count. |

These commands change running Port 1 state and reset on worker restart. A stopped port or MAP interrupts its active sessions. Saved WordPress settings still apply at startup. Port 2 and radio port settings are managed separately. BBS and Node maintenance help is shown only to sysops.

### NTS traffic

WordPress administrators with approved linked packet profiles can use
`ST postal-code@NTS-route` to enter a complete radiogram in the BBS terminal.
Enter the digital subject, the radiogram with both BT separators, and then
`/EX` to save for review. `LT` lists traffic, `RT n` reads traffic by number,
and `LD` lists locally delivered traffic. `DT n` accepts traffic for local
delivery. Use `D n` after confirming local delivery. Use the WordPress NTS
Traffic page to release a radiogram to FBB or record an undeliverable outcome.

Use the WordPress NTS Traffic detail page to record delivery attempts,
confirmed delivery details, or an accepted handoff to another net. Record the
accepting station, circuit or net, mode, and actual UTC time for a handoff.
An accepted handoff closes waiting packet relay and leaves any active FBB
transfer alone.

The detail page shows HX instructions and can link an operator-entered service
radiogram to the original traffic. Verify the digital destination and address
the service report to the original station of origin at the same precedence.
Saving creates a review item. Release it separately from the NTS workspace.


## Caller Settings

Open **Caller Settings** from the authenticated terminal menu or enter `SETTINGS` to see account access and the current preferences. Use commands such as `SETTINGS NEWMAIL all`, `SETTINGS READER unread`, `SETTINGS DISPLAY cp437`, `SETTINGS MENUS text`, `SETTINGS HELP expert`, `SETTINGS PROTOCOL ymodem`, or `SETTINGS QUOTE off`. The quote preference applies to terminal bulletin replies. Expert help suppresses menus that would otherwise appear automatically at login, after commands, or when changing Node/BBS/FidoNet contexts. Explicit MENU, HELP or ?, area lists, readers, and other requested screens remain available; the display encoding is unchanged. Use SETTINGS HELP normal to restore automatic menus, or X to toggle for this session at the Packet BBS prompt. On Web Terminal, SSH and Telnet, Either Expert or BBS on the Packet user record takes precedence over saved Normal help. An expert starts at a text prompt and can still request a menu with `MENU` or `MAIN`. For an immediate session display or navigation override, use the existing display and menu commands.

Use `SETTINGS PROFILE NAME`, `QTH`, `ZIP`, or `HOMEBBS` followed by a value to edit the supported profile fields. Use the Packet profile on the web to request a callsign. The **Caller Settings** tile at the bottom of the web BBS home’s right column shows the same account preferences for linked callers. Account approval and Packet posting grants are managed by the sysop.

New interactive callers can take a first-login tour with `GUIDE TOUR`. It covers display settings, navigation, personal mail and services available to the caller. Enter a topic number from 1 to 4, or use `GUIDE TOUR DONE` or `GUIDE TOUR SKIP` to dismiss the invitation. You can replay the tour from Caller Settings on the web or with `GUIDE TOUR` in the terminal. Expert Mode, BBS-flagged logins and native RF sessions keep their normal sign-in prompts.

Use `HELP access` or **Help → Service and mail access** on the web to see enabled mail modes and account restrictions. Service help can explain a disabled port, missing caller approval or a station policy denial. The same information is available in Web Terminal, SSH and ANSI Telnet.

In guided personal mail use `/SAVE` to keep an unfinished message. Open `GUIDE DRAFTS` to resume it on any interactive terminal, or open **Drafts** in web Personal Mail. Use `GUIDE BOOK` to manage typed addresses, `/BOOK` at a delivery prompt to look up a contact and `/USE ID` to select it. `SETTINGS NOTIFY` lists per-mode notice options. For example, `SETTINGS NOTIFY JS8 TERMINAL` selects terminal notices and `SETTINGS NOTIFY RF APRS JS8 OFF` opts out of APRS notices for JS8-originated mail when those notices are configured by the sysop. See [Personal Mail](Unified-Mail.md).

## New Mail across areas

Use **New Mail** from an authenticated ANSI menu or enter `NEWMAIL` for unread counts across your subscribed Packet bulletin and echomail areas. `NEWMAIL ALL` includes all readable public areas. Select an area from the ANSI list or enter `NEWMAIL OPEN number` using its conference number to open the unread list. In a text session, use `R number` to open a message. Opening the scan leaves messages unread.

On the BBS web home, **New Mail** offers the same scopes and links to the existing unread area readers. To mark the remaining messages in the selected scope as read, choose **Catch up / Mark all read** and confirm. For terminal use, enter `NEWMAIL CATCHUP CONFIRM` for subscribed areas or `NEWMAIL CATCHUP ALL CONFIRM` for all readable areas. A linked account shares read progress between sessions.

## Offline mail with QWK/REP

After signing in over Telnet, enter Packet BBS or FidoNet mail and use:

- `QWK DOWNLOAD` or `QWK DOWNLOAD ZMODEM` to receive a QWK in your terminal client's ZMODEM receiver.
- `QWK DOWNLOAD YMODEM` to use YMODEM. Start the client's YMODEM receive command when prompted.
- `QWK UPLOAD YMODEM` (or `QWK UPLOAD`) or `QWK UPLOAD ZMODEM` to send one REP archive of up to 4 MiB from a binary Telnet client. Start the selected send protocol when prompted. A verified account is required.
- `QWK PRIVATE ON` or `QWK PRIVATE OFF` opts an eligible verified caller into or out of private Personal Mail in conference 0. `QWK PRIVATE` shows the saved setting. It is off by default.
- `QWK AREAS` to list conference numbers. An asterisk marks an area in your scan. Use `QWK AREAS number` to continue after that number.
- `QWK SELECT 1,3` sets the QWK download list to conferences 1 and 3. `QWK ALL` downloads from all enabled areas. These commands leave posting subscriptions alone. On the web, **Echomail groups** and **Bulletin areas** use separate **Subscribe** and **Download** checkboxes for each area. **All** and **None** act on one column at a time. Choose **Save area preferences** before opening **Offline mail** to transfer files.

Enable Telnet binary negotiation in the terminal client. After a completed transfer, the BBS updates the echomail read pointers and the caller’s Packet bulletin read marks. In the terminal bulletin reader, press `U` to switch between All and Unread. Read marks persist across sessions, including for terminal-only accounts. If a transfer times out, is cancelled, or disconnects, reconnect if needed and use the same download command to receive the retained QWK again. Changes to your scan selection apply when the BBS builds the next packet.

For browser REP upload, enter `QWK WEB` over Telnet or SSH. Open the displayed HTTPS address and enter the one-time code within five minutes. This opens a 30-minute transfer session under the same BBS account, including terminal-only accounts. You can also download a QWK from that page. Confirm a web download after saving the file, and use **End terminal transfer session** when finished. The BBS web home's Offline mail link uses your signed-in WordPress account.

Pending accounts can download public mail. To upload replies, sign in with a verified account and check each REP result. Packet posts require an approved callsign and bulletin posting permission. Echomail applies its normal posting and moderation rules. Private downloads contain only your unread, undeleted Packet Personal Mail; confirmation marks the included messages read. Private replies to an available owned Personal Mail message use the original stored sender (Packet, ISP, or JS8 pickup); existing permission, route and size rules apply. For new private messages in conference 0, clear the reply reference and set To to a base callsign, CALL@route or CALL@JS8 (local pickup, no immediate RF). For longer destinations set To to SMTP and start the body with TO: email, or set To to FTN and start with ADDRESS: FTN-address followed by TO: recipient-name, then the message. Use a real destination in place of each placeholder. This supports new FidoNet netmail submission, including offline FidoNet inbox export and referenced NetMail replies. Keep private QWK files confidential; changing private inclusion discards an unconfirmed staged packet.


## Caller file areas

Enter `FILES` from the Node, Packet BBS, or FidoNet prompt when the sysop has enabled the catalog. From the Main Menu choose **File Areas → Browse areas**. Signed-in callers can use the catalog from Telnet, SSH, or the browser terminal. On an enabled AX.25 port, approved callers can browse the same catalog and download one published file at a time with YAPP. Verified callers can upload to an eligible area using YMODEM or ZMODEM over binary Telnet or the BBS home **Files** tile. Track submission status in the web catalog while the sysop reviews it. FidoNet transit-only file areas are private worker areas managed in WordPress File Settings or by authorized FileFix requests.

In Web Terminal, SSH and Telnet, the **File Directory** shows the available folders and published counts. Select a folder with the arrow keys and Enter, or type its number. Files open newest first. Choose **Sort by Name** or **Sort by Date** again to reverse the order. Select a file to read its description, then use `MENU` to redraw the list. Use `BACK` or `0` to return to the directory and again to leave it. Custom Files screens can still use `AREAS` to open the directory.

On a connected AX.25 terminal, enter `FILES`, choose a file with `LIST` or `INFO <id>`, then enter `GET <id> YAPP`. Start YAPP receive in your terminal. The port's file-size and estimated airtime limits apply. YAPP-C checksums and client-requested offsets work with compatible receivers. Use the same catalog entry when resuming. The BBS records a receipt after the client acknowledges end of transfer. BPQTermTCP callers can use the web catalog.

| Command | Action |
| --- | --- |
| `AREAS` | List readable file areas and upload-only areas available to verified callers. |
| `AREA <id>` | Browse an area. Use `AREA 0` for all readable areas. |
| `SORT NAME`, `SORT DATE` | On Web Terminal, SSH and Telnet, reorder the current results and return to page one. Repeat to reverse the order. |
| `LIST` | List files in the selected area and clear search and date filters. |
| `SEARCH <words>` | Search names and descriptions in the selected area. |
| `NEW` | Scan files published since your previous Files visit, through the start of this visit (UTC). The first visit displays all available history. | 
| `NEW YYYY-MM-DD` | List files published on or after the given date, using the site's time zone. |
| `MORE`, `PREV` | Move through the current results. |
| `INFO <id>` | Read the description and see download availability. |
| `BROWSE <id> [page]` | List eligible archive member names and sizes without extraction. |
| `GET <id> [YMODEM\|ZMODEM]` | Download one file in a Telnet client with binary mode enabled in both directions. The default protocol comes from Caller Settings. |
| `GET <id> [YAPP]` | Download one file on a connected AX.25 port with YAPP enabled. |
| `MARK <ids>` / `UNMARK <ids>` | Select or deselect up to 20 downloadable files; separate IDs with spaces or commas. Marked entries show an asterisk. |
| `BATCH LIST` / `BATCH CLEAR` | Review or clear the current selection. |
| `BATCH [YMODEM\|ZMODEM]` | Download selected files in one binary Telnet transfer session. |
| `UPLOAD [YMODEM\|ZMODEM] <area-id> <description>` | Send one file for private sysop review (verified callers only); omitted protocol defaults to YMODEM. |
| `BACK` | Return to the menu you came from. |

Use the number shown after `#` in the catalog. Start the corresponding receive command in your terminal client when prompted. A transfer canceled before protocol completion can be started again with `GET`. The Files prompt returns after the transfer. A successful catalog download records a file receipt, independently of QWK and mail read state. In a batch, each file is recorded when its own end-of-file acknowledgment is received; unconfirmed files remain selected after an interrupted session. Duplicate portable filenames cannot be sent in the same batch. The selection persists across area and page navigation, but ends when you leave Files. For example, `MARK 12 15`, `BATCH LIST`, `BATCH YMODEM`. For upload, `UPLOAD 2 Test archive` prompts you to send one file using YMODEM. The filename must be safe and the file within the sysop's limit; it stays private and pending until approved. Use `UPLOAD ZMODEM 2 Test archive` for the same submission using ZMODEM. Archive metadata listings show names and sizes without extracting files. ZIP, TAR and ARJ have PHP paths; optional libarchive-tools adds TAR.XZ, extended TAR, 7z, RAR and LHA/LZH. Corrupt archives, unavailable decoders and resource limits fail closed. `NEW` uses the prior Files-entry timestamp shared with browser visits, and remains fixed across paging; an entry published in the boundary second may repeat rather than be missed. `NEW YYYY-MM-DD` retains the explicit date filter. The browser supports ZIP and supported TAR browsing and a previous-visit scan too. A browser catalog visit lasts 30 minutes.


### ANSI menu artwork

In **Caller Settings**, choose **Theme: station default**, **Classic**, **Amber**, or **Green**. The same preference appears on the web Caller Settings page and applies to Web Terminal, SSH, and ANSI Telnet when you sign in again. A graphical menu changes color as soon as you select a theme. `SETTINGS THEME DEFAULT|CLASSIC|AMBER|GREEN` works from a terminal prompt. Station default follows the sysop's menu color; Classic restores the station's original terminal color settings. The preference belongs to your account and does not change Expert Mode or automated BBS sessions.

The BBS includes original framed 80×25 ANSI artwork by default, with no upload required. The sysop may disable or replace artwork for the Node, Packet BBS, FidoNet, Files, Doors, Chat, New Mail, Caller Settings, Offline Mail, and Sysop menus, including personal/netmail and bulletin/echo/file area selectors. On compatible non-RF Telnet, SSH and browser terminals, use `MENU`, arrows, Enter, and the displayed numeric or configured letter shortcuts. Type the full menu number and Enter for numbered menus with ten or more choices. The original commands remain available. Dynamic lists show current permitted entries. `MENU OFF` or `DISPLAY ASCII` (alias `DISPLAY TEXT`) restores text; RF always receives text. A smaller terminal or split monitor uses the built-in layout. The configured BBS name and your recorded first name, approved callsign or username appear in the bundled greeting. The optional ANSI Telnet login shows Guest before authentication. Chat, games, readers and transfers keep their normal behavior. For the Files commands requiring arguments, selecting a menu action shows the syntax. See [Terminal Screens settings](Web-Sysop-Guide.md#custom-node-and-files-screens).


## Sending JS8 station queries

With JS8Call, `MON <port>`, the JS8 Console, and station activity on the web Received Map show decoded over-the-air text, including mail and pickup requests. Mailbox TX request notices identify the request type.

At the **Node** prompt, enter `JS8 HELP` or `JS8` to list the supported commands. Choose a transmit-enabled JS8 port, or omit the port if only one is available.

```text
JS8 7 K1ABC SNR?
JS8 7 K1ABC INFO?
JS8 7 K1ABC GRID?
JS8 7 K1ABC STATUS?
JS8 7 K1ABC HEARING?
JS8 7 K1ABC QUERY CALL W1XYZ?
```

Replace `K1ABC` with the station you want to contact. In the last command, `K1ABC` checks whether it has heard `W1XYZ`.

You need a verified BBS account and an approved callsign that matches the local station or is eligible for cross-callsign access on the selected port. The worker checks the account again before sending. A disconnected or Listen only port cannot transmit. **Queued** means the request is waiting for authorization and modem checks.

Use `MON 7` to watch the transmit request, modem TX/PTT events and any decoded reply. In ANSI mode the lower monitor pane stays open while you navigate local menus and readers. `CLR` redraws both panes. Full-screen doors and binary transfers temporarily hide the pane and restore its recent activity when you return. Use `MON OFF` to close it.

### How to interpret @ALLCALL and rig status

A station asking `@ALLCALL QUERY CALL W1ABC?` wants a recent reception report for W1ABC. A directed answer such as `N6GRG YES -10 (27M)` reports a signal heard 27 minutes ago. A display ending at `QUERY CALL` may be incomplete. The worker waits for a qualifying request. `QUERY MSGS` can advertise available mail. It does not retrieve the message body.

Use **Utilities → Radio Tools → JS8 console by port** to choose an enabled port. A sysop can enter `RIG STATUS` in that console. For JS8Modem, check the age of the sample, PTT, connection counts and failure streak. A zero queue depth can coexist with PTT on. See [JS8 settings](Web-Sysop-Guide.md#js8-port-settings-and-verification) for ownership and cooldown controls.

## JS8 Personal Mail and RF pickup

Read messages delivered through JS8 from the same **Personal Mail** reader you
use for Packet mail. From the Node prompt, verified linked users can enter:

| Terminal command | What it does |
| --- | --- |
| `JS8 HELP` | Shows JS8 commands and mailbox guidance. |
| `JS8 PICKUP` | Shows your current RF pickup setting. |
| `JS8 PICKUP JS8` | Allows RF pickup of JS8-origin messages. This is the default. |
| `JS8 PICKUP ALL` | Allows RF pickup of eligible Personal Mail from all sources. |
| `JS8 PICKUP OFF` | Turns off your RF pickup. |

`JS8 PICKUP` is a Node prompt command for your own mailbox. If you are in the
JS8 Console, enter `EXIT` first. The sysop controls whether the port offers RF
pickup. Your preference controls which of your messages are eligible.

Send the following commands over RF from JS8Call, using your BBS's station
callsign in place of `KO4YAW` where appropriate:

| JS8Call RF text | What it does |
| --- | --- |
| `KO4YAW MSG HELLO` | Delivers to the station callsign. |
| `KO4YAW MSG TO:K1ABC HELLO` | Delivers to the verified recipient or holds it for guest pickup. |
| `KO4YAW QUERY MSGS` | Requests the first eligible unread message ID and a count of additional messages. |
| `KO4YAW QUERY MSG 123` | Requests that message. The response can show the next ID. |

An `ACK` means the BBS stored the message. A `LONG MESSAGE` reply gives the
site address so you can sign in and open Personal Mail. A query or local RF
transmit cycle leaves the message unread. Use the next ID in the reply to
continue RF pickup, and use the browser or terminal to mark Personal Mail read.
Guest users can request a message again until it expires or they verify.

### JS8 Console

From the Node prompt, enter `JS8 CONSOLE 7` to open Port 7 without the Node menu.
If there is one enabled JS8 port, `JS8 CONSOLE` selects it automatically.
The console shows the JS8 monitor feed in UTC. ANSI clients get a full-screen
view and plain-text clients get a line-oriented prompt. Type `WD4KAV HEARING?`
or another station query directly. `HELP` lists the queries and `EXIT` returns
to the Node prompt and restores any previous monitor. The usual approved caller
and radio transmit checks still apply. Listen-only ports can display activity.

**Who answers station requests**

The port card saves confirmation independently of the selected mode. Select **BBS managed** to use it. Sysops can use `RIG STATUS` to check the response owner, native AUTO, HB and HBACK, the configured BBS features and transmit holds. Choose ownership on the JS8Call port card. Conservative requires AUTO off. BBS managed also permits AUTO on after the sysop confirms the local-only allowlist and disabled native heartbeat controls. JS8Call managed suppresses the BBS storage ACK, RF mailbox replies, heartbeat mail offers, standard queries and microblog replies. Native mailbox IDs are separate. The allowlist is operator-confirmed and cannot be read by the API. See [port setup](Web-Sysop-Guide.md#automatic-response-ownership).

**JS8 Console display preferences**

Type `CLEAR` or `RESET` by itself to clear the current screen and return to the JS8 prompt. New traffic continues on the same port. Both commands preserve display preferences, mailbox offers, queued messages and logs. Neither sends anything over RF.

| Command | Default | What changes |
|---|---|---|
| `DEBUG [ON\|OFF]` | OFF | Turn on PTT, raw TX events, individual frames, heartbeat API and retry details, and receive protection notices. Failures and transmit hold warnings remain visible either way. |
| `SHOWHB [ON\|OFF]` | ON | Turn off routine received heartbeats and plain heartbeat SNR replies. Mail offers including `MSG ID`, outgoing requests and other station traffic remain visible. |

Enter either command alone to check its value. Changes apply immediately to new output and follow your account across ports and logins. To see all activity, use `DEBUG ON` and `SHOWHB ON`. Neither setting changes `MON`, web activity, logs, mailbox processing or radio operation.

With `DEBUG OFF`, the console waits for assembled text when the JS8Call worker can match fragments. Unmatched traffic remains visible. After more than 60 seconds without another matching fragment, the console shows the available parts with `[INCOMPLETE]`. SHOWHB affects only the display.

`JS8 HEARD XX9XXX` at the Node prompt, or `HEARD XX9XXX` in the JS8 Console,
shows the latest HEARING report decoded from that station. Partial reports are marked. Reports
addressed to other stations also count. This command reads the saved report
without transmitting. Reports expire with the JS8 activity retention setting.

### JS8 reachability

Use `JS8 WHOHEARD` and `JS8 ROUTE XX9XXX` at the Node prompt. In the JS8
Console, use `WHOHEARD` and `ROUTE XX9XXX`. These commands read recent local
HEARING reports and the optional shared PSK Reporter cache. The JS8 Received
Map has equivalent views. Route observations show the direction, time, and
frequency. A candidate is evidence for further testing and never sends a message.

On the Received Map, **Show orange PSK Reporter pins** overlays recent reports with a valid receiver grid. Local RF pins are colored by band. The purple pin marks the local station.

Use PORTS, MON 8 or JS8 CONSOLE 8 (replace 8 with your logical port). Raw decoded frames show SNR, offset, mode, frame flags and fresh rig frequency when available. Locally assembled observations require first/last flags, contiguous UTC slots, bounded buffers and an unambiguous channel; missing or ambiguous fragments are not delivered as messages. History supplied in hello is not replayed. Map, Heard Groups and hearing history include passive observations; group subscriptions are unknown. RX STATUS, RX BUFFERS and RIG STATUS show read-only diagnostics for sysops. JS8Net's flattened text and flags do not establish protocol frame class or checksum-valid directed messages; microblog POST and mailbox content remain observation only, not bulletin or Personal Mail inserts. No RF transmissions, automated replies, queue submissions, tuning or group mutations are enabled through JS8Net. Those require later backend work. JS8Call remains unchanged.

For direct `MSG` requests, the BBS starts an ACK observation window when transmission ends. On the JS8 port card, **ACK observation window** defaults to 3 minutes and can be set from 1 to 60 minutes. Manual and scheduled heartbeats and BBS heartbeat replies wait while any ACK window for that port is open; a pending heartbeat remains queued and is retried after the window closes, subject to normal radio readiness. Other transmissions can still occur. A matching ACK is only a possible acknowledgment: it does not prove delivery or storage. If overlapping requests to the same station cannot be distinguished, the BBS does not assign the ACK to either request. Station query replies are tracked separately and do not open an ACK window.

### Sending storage messages from the JS8 Console

**Store a message for JS8 pickup**

In the JS8 Console, use `MSG TO:XX9XXX MEET AT NOON` or `MSG TO: XX9XXX MEET AT NOON`. Use the selected JS8 Mail port and a verified operator matching the station. Prefix the command with a remote callsign to request storage over RF.

In **Packet Station → Personal Mail → Compose**, type `XX9XXX@JS8` or check **Store for JS8 Pickup**. The suffix selects the checkbox automatically. Clear the checkbox to remove the suffix and return to Packet delivery. Leave Home BBS blank. An approved profile with Permit Email is required. The subject stays in the inbox. Only the body is used for RF pickup. Replace XX9XXX with the recipient’s callsign.

Enter one line of up to 160 JS8 characters. The BBS stores it in uppercase and confirms the message ID. Storage never transmits, queues Packet forwarding or falls back to Packet. An enabled JS8 Mail and RF Pickup port is required. Web deposits use the lowest numbered eligible port for guest limits, expiry and logging. Guest mail can be picked up before verification. Verified mail remains in Personal Mail even with pickup off. JS8-only and All allow pickup. Eligible unread IDs can appear in heartbeat replies and `QUERY MSGS`. Use `QUERY MSG ID` with the number to retrieve. Neither advertising nor RF retrieval marks mail read.

**Sending under your own callsign through the BBS.** On a port with cross-callsign transmissions enabled, signed-in approved users with verified callsigns can use the usual Console commands unless the sysop has blocked their WordPress ID or callsign. No individual setup is required. The modem still transmits as the station. For example, with caller `XX9XXX` (a placeholder) and station `KO4YAW`, `DESTCALL MSG MEET AT NOON` sends `DESTCALL MSG FROM XX9XXX AT KO4YAW MEET AT NOON`. Replace `DESTCALL` with a different station. The BBS adds the author after any `MSG TO:RECIPIENT` header. Leave room for the author in the 160-character body. Omit your own `FROM`, `VIA` and `*DE*` markers.

Eligible callers can send station queries on the map, at the Node and in the Console. Native replies describe the RF station. Console `QUERY MSGS` checks offers for the station. Cross-callsign access gives no access to `GET`, group transmissions, heartbeat or radio controls. `SEND` still requires automatic routing. Explicit or automatic relay use also requires relay permission.

**Getting a reply.** Ask the other station to send `KO4YAW MSG TO:XX9XXX TEXT` with the real station and caller callsigns. With JS8 Mail enabled, check Personal Mail. Use `OUTBOX` and `TRACK ID` on the sending port. A unique addressed match within 24 hours shows `REPLIED` and the mail number. Ordinary RF replies and ACKs stay visible as activity and cannot identify a private recipient. Only one cross-callsign request per destination and port can be active at a time. `CANCEL ID` works before submission.

In the JS8 Console, enter `CALLSIGN MSG MESSAGE` to send a storage message to that station, or `CALLSIGN MSG TO:RECIPIENT MESSAGE` to store it there for another recipient. Use a transmit-enabled JS8Call port and a verified account with a station match or enabled cross-callsign access. The console reports queueing. The remote station controls storage and acknowledgments.

Use `CALLSIGN QUERY MSGS` to list messages held by a remote station and `CALLSIGN QUERY MSG ID` to retrieve one. Enter `CALLSIGN MESSAGE` for direct text. Use `RELAYCALL>DESTCALL>MESSAGE` for an explicit native path. `RELAYCALL>MESSAGE` addresses the first station and specifies no further destination unless the message starts with a callsign followed by a space or `>`. The console also accepts `CALLSIGN SNR REPORT`, `CALLSIGN INFO TEXT`, `CALLSIGN GRID LOCATOR`, and the directed commands `AGN?`, `QSL?`, `QSL`, `YES`, `NO`, `HW CPY?`, `RR`, `FB`, `73`, `SK`, and `DIT DIT`. Each command goes through the existing caller identity and transmit checks. The remote station determines how it replies or relays.

Both relay roles default off. The sysop must enable outbound relay use and select traffic types. A blank relay blacklist allows all stations. A listed base callsign blocks that station and its portable variants anywhere on the path. Cross-callsign access is a separate port switch. Use distinct callsigns and omit `*DE*` and `VIA` history. A queued request can still fail the worker’s band, duplicate, rate or radio checks. Watch `MON` for the reason. Neither a modem TX event nor an ambiguous ACK proves delivery. `ROUTE` only shows observations. Forwarding and ACK return each require explicit activation. Local `MSG TO:` and `@JS8` pickup remain local.

| JS8 Console command | Action |
| --- | --- |
| `ROUTE DESTCALL [BAND]` | Preview ranked text paths and alternatives. No transmission. |
| `SEND DESTCALL TEXT` | Choose a direct or eligible relay path on the current port and channel. |
| `SEND DESTCALL MSG TEXT` | Request remote storage. Persistent queueing requires a separate opt-in. |
| `RELAY RELAYCALL DESTCALL TEXT` | Request one explicit relay. Substitute two distinct callsigns. |
| `SEND VIA RELAYCALL DESTCALL TEXT` | Same request using the longer spelling. |
| `RELAY RELAYCALL DESTCALL MSG TEXT` | Request remote storage with deposit permission. |
| `OUTBOX` | Show up to ten of your pending or recent requests on this port. |
| `TRACK ID` | Enter the number printed when queued. Shows the path, UTC transmission history, elapsed time and any failure reason. |
| `CANCEL ID` | Cancel before the worker starts submission. An on-air transmission cannot be recalled. |

Replace `DESTCALL` with an individual callsign. For example, `SEND XX9XXX MSG ARRIVING AT NOON` uses a placeholder. `SEND` requires a verified, authorized caller and an enabled traffic type. It prefers direct two-way evidence, then fewer relays and fresher observations. The preview is for text. Deposits require their own traffic switch for routing. Use `SEND VIA` to specify the relay yourself. Ordinary directed commands and local pickup never enter automatic routing.

Use `TRACK ID` for the path, waiting reason, attempt count and next check. `QUEUED` includes `WAITING_ROUTE`, `ROUTE_SELECTED` and `WAITING_RADIO`. You can cancel until `SUBMITTING`. The BBS never retries a modem write automatically.

#### Reading transmission feedback

Your numbered requests in the current Console show progress even with `DEBUG OFF`. Live lines use the Console clock. `TRACK ID` retains UTC history on the same port after you reconnect. Use `DEBUG ON` for individual PTT changes and raw frame events.

| What you see | What it tells you |
|---|---|
| `SUBMITTED` | The BBS wrote the request to the JS8Call API. |
| `TRANSMITTING` | The worker observed a possible matching `TX.START`. |
| `TX COMPLETED (2m 12s)` | The worker observed `TX.END`. The example duration runs from start to end, including pauses between frames. For an individual MSG, the Console allows at least 60 seconds after completion for an ACK. |
| `ACK RECEIVED` | `POSSIBLE_ACK` is a tentative direct match. `RELAY_ACK` covers the first hop only. `DESTINATION_ACK` follows the recorded reverse path. |
| `DELIVERY UNCONFIRMED` | The tracking window expired without a matching acknowledgment or submission was interrupted. Check the preceding events before resending. |

JS8Call supplies no request ID on these transmit events or RF ACKs. A completed local transmission can remain unconfirmed. Neither modem activity nor a path match establishes mailbox storage or reading.

For group traffic, enter `@MYGROUP HELLO EVERYONE`, `@MYGROUP SNR?`, or `@MYGROUP MSG MESSAGE` directly in the JS8 Console. Existing verified, station-matching transmit permissions and modem preflight still apply; no sysop role is required. The destination is sent once through TX.SEND_MESSAGE (not expanded into individual callsigns). JS8 compound group names allow up to eight alphanumeric characters after @, excluding supported slash separators (for example `@GROUP/1`; compound slash slots follow the third or sixth non-slash character, including @); `@ALLCALL HELLO` is also supported. `@HB` and group heartbeat or relay commands are reserved/not supported. An addressed group station may reply to queries or save a group MSG in its own inbox and send an ACK depending on its implementation/configuration; multiple stations may respond. Stock JS8Call does not process SNR?/MSG addressed to @ALLCALL as it does a subscribed group. Group replies appear in live activity; use individual callsigns with MAILBOX/GET for correlated retrieval. Local group mailbox delivery requires separate permission and subscription.

### JS8 transmit queue and receive diagnostics

Open the JS8 Console on the port you want to inspect. The following commands require sysop access. At the Node prompt, open the Console first. Ordinary callers can continue to use `OUTBOX`, `TRACK ID` and `CANCEL ID` for their own requests.

| Console command | What it does |
| --- | --- |
| `TXQUEUE` | List pending BBS transmissions, their age, UTC expiry and wait reason. Check the port summary for a hold, PTT, cooldown, preflight or receive protection. |
| `TXQUEUE ID` | Look up a pending seven-digit request on this port. Enter the digits without `#`. |
| `TXQUEUE CANCEL ID` | Cancel a numbered request before submission, including another caller’s pending request. System replies and incoming relay work are view-only. |
| `TXQUEUE HOLD` | Pause new BBS submissions. The hold survives worker restarts. Reception, native AUTO, radio controls and expiry clocks continue. |
| `TXQUEUE RESUME` | Release only the queue hold. The worker repeats readiness checks. Expired work stays expired. |
| `RX STATUS` | Show connection, PTT, last decode, directed receive protection, eligible reply peer and active assembly count. |
| `RX BUFFERS` | Show incomplete assemblies by callsign, dial, speed code and offset, with byte count, age and idle seconds. Entries idle over 60 seconds drop from the display. No message text is shown. |

In **Ports & Radio → Radio ports → JS8 routing and delivery → Forwarding Queue**, refresh to see each port and use **Hold queue**, **Resume queue** or **Cancel**. The list combines caller requests, incoming relays, mail ACKs, pickup, automatic replies, blog traffic and due heartbeats. If worker status is unavailable, local replies and RX diagnostics are missing. A blank list in that state cannot establish that the port is idle.

Queue hold cannot recall a submission or stop a transmission in progress. `HALT` stops the modem and can discard work. `RIG RESUME` and `BLOG RESUME` release their separate holds. Check `RIG STATUS` for ownership and `HB STATUS` for future heartbeat deadlines. A queue entry or modem response alone does not confirm RF delivery.

Multiple callers can queue work. Each JS8Call port accepts up to 16 waiting interactive requests with a three-minute initial lifetime. Mailbox replies, ACKs and automatic pickup precede heartbeats. A pending `GET` can move ahead of ordinary requests on that port. After three foreground selections the worker gives due forwarding or repost work a turn when receive protection allows. Existing permissions, duplicate limits and modem checks still apply.

### JS8 group mail

In **Packet Station → Personal Mail → JS8 group mail**, choose **Subscribe** or **Unsubscribe**. In the JS8 Console, `GROUPMAIL` lists eligible groups. Use `GROUPMAIL @CLUB ON` or `GROUPMAIL @CLUB OFF`. At the Node use `JS8 GROUPMAIL @CLUB ON`. Replace `@CLUB` with an approved group. This preference follows your verified account and callsign across eligible ports. It does not change the modem or send a transmission.

A complete `@CLUB MSG MEETING AT NOON` from an allowed sender creates an unread Personal Mail copy for each eligible subscriber except the sender. The subject identifies the group. No guest delivery, Packet forwarding, BBS ACK, heartbeat offer or RF retrieval occurs for these copies, even with pickup set to All. The modem has separate native controls. Group chat, `MSG TO:`, missing frames and relay history are excluded. The BBS suppresses repeated copies of the same normalized body from the same sender to the same group and account across ports for 24 hours. RF callsigns are claims and can be impersonated.

### Passive group discovery

On JS8Call TCP ports, completed directed API events addressed to a valid group (except routine `@HB` and `@ALLCALL`) are recorded even when the sender has no grid. The Console/MON announces `New group discovered: @MYGROUP` once per retained group on a port. Normal traffic and history stay unchanged. `HEARDGROUPS [BAND]` lists observations across enabled JS8Call and JS8Net receive ports; `HEARDGROUP @MYGROUP [BAND]` lists observed senders and their most recent traffic. Both are read-only for standard users; bands default to all, including unknown. The JS8 Map **Heard Groups** table shares the existing band and time filters and refresh, with first/last heard, latest reported frequency, unique senders and local subscription status per group, band and port. A sender is not necessarily subscribed. Subscription appears unknown when no fresh correlated modem list is available. History follows the port's existing activity retention (default 24 hours, 1–168 hours) and bounded 1,024 sender/group/band records per port; first heard reflects retained records, not a permanent directory. Endpoint changes invalidate old group snapshots. Discovery never transmits RF or joins groups, and works in Listen only; JS8Net includes locally assembled observations only; subscription state is unknown.

In the JS8 port card under **Sysop radio controls → Heard groups on this port**, click **Subscribe** to add a group without replacing existing subscriptions. Sysops can also use `GROUPS ADD @MYGROUP` in the Console. On JS8Call, the worker reads the native list using idle preflight and verifies the modem response. On JS8Modem, the BBS saves a separate list per port. The card shows saved and heard groups in one table, with **Subscribed** and **Unsubscribe** or **Not subscribed** and **Subscribe** in each eligible row. A saved group outside retained heard history remains in the table with **Not in retained history**. These labels describe the saved BBS list; the worker must load the setting before it takes effect. Sysops can also use `GROUPS REMOVE @MYGROUP`. `GROUPS` lists, `GROUPS @GROUP ...` replaces, and `GROUPS CLEAR` clears the selected driver's list. The limit is 16 groups. JS8Modem lists survive restarts and conversions among JS8 drivers; they do not change the native JS8Call list. Discovery alone never subscribes or transmits. Personal Mail opt-in and group-mail rules are separate.

Sysops can enter `HB` inside the JS8 Console or `JS8 HB 7` at the Node to request a one-shot heartbeat outside the recurring interval. The JS8 Received Map also offers **Send Heartbeat** when a transmit-enabled JS8Call port is connected. These controls use the Ports card’s manual heartbeat checks. Queue confirmation does not establish RF transmission.

### JS8 web messaging and transmission status

**Received Map → Show Routes** opens a read-only preview for the selected station. It lists eligible automatic paths by port and traffic type, the oldest link, estimated transmissions and your latest retained destination ACK or addressed reply when available. Each leg counts once, excluding frames, retries and responses. Green lines indicate direct paths, blue preferred relays and dashed orange alternates. Lines require the local position and visible stations with grids on the same band. Missing coordinates do not prevent routing.

Under **Send Query** or **Send Message**, choose a port. **Send Direct** uses that station without a relay. **Send via Relay** requires one unblocked callsign in **Preferred relay**. **Automatic Route** lets the worker choose again at send time. A preview never queues traffic or changes frequency. Port, peer, band and account permissions still apply.

**Packet Station → Personal Mail → Compose** defaults to **Normal delivery**. Keep that selection for local **Store for JS8 Pickup** or `@JS8`. For public RF delivery, clear pickup and Home BBS. Enter the recipient in **To callsign**. Direct, automatic and relay modes send `MSG`. **Deposit at Remote JS8 Mailbox** sends `MSG TO:` directly to the separate mailbox station for that recipient. Only the single-line body goes on air, up to 160 characters including caller identification. RF delivery requires an approved profile with Permit Email. A failed RF request never switches to Packet or SMTP.

Open **JS8 Outbox** on the map or in Personal Mail and refresh to check progress. You can cancel pending requests before submission. Use the same account and port for `TRACK ID` or `CANCEL ID` in the Console. The outbox shows the selected path, status and any linked Personal Mail reply. Automatic requests may be waiting for a route. Check this outbox for automatic sends even if **Latest Transmission** still shows an earlier direct request.

After a caller’s individual JS8 `MSG` transmission completes, its body is saved in that account’s Personal Mail sent and queued list as **Sent via JS8 (delivery unconfirmed)**. This is a completed record and is not queued for Packet forwarding or another delivery mode. A modem completion or possible ACK does not confirm remote delivery. Queries and transmissions that do not complete do not create a sent copy. Direct sent copies use the same message and recipient rules as the JS8 Console; the remote mailbox decides whether it accepts a deposit. This change does not recreate copies for earlier transmissions. The temporary JS8 Outbox remains available for tracking.

Authorized callers can open a station card and choose **Send Message** for directed text, `MSG`, or `MSG TO:`. The selected station is the RF destination. For `MSG TO:`, enter the callsign that should receive the stored message. The map’s **Latest Transmission** section shows the most recent web or console request for the signed-in WordPress account and refreshes automatically. It distinguishes BBS queueing, submission to JS8Call, observed TX start/end, and a directed ACK from the destination after a storage send. JS8Call does not tag these TX events or ACKs with a request ID, and TX end can also mean the transmission was halted. A matching ACK is evidence from the destination, while mailbox storage must be checked at that station.

### Directed JS8 weather replies

On a saved JS8Call port card, use **Save Weather File** to enter the shared APRS **Weather text file (WXFileName)** path. APRS can remain disabled and coordinates are optional for JS8. Enable **Reply to directed WX? requests** and optionally set the report location, for example `AURORA CO`. From a remote JS8Call station, send `CALLSIGN WX?`, replacing CALLSIGN with the BBS station callsign. The worker replies directly to the sender. Listen only and radio readiness checks apply. The worker skips missing, malformed, and stale observations. It uses the file’s UTC observation header when present and the file modification time when the header is absent. Zero hourly rain, rain since midnight, and solar values display as zeros. Absent fields display as `N/A`.

### Retrieve stored JS8 messages

In the JS8 Console, enter `MAILBOX CALLSIGN` to send `CALLSIGN QUERY MSGS`. When the remote station offers an ID, enter `GET ID` to send `CALLSIGN QUERY MSG ID`. Enter `MAILBOX` by itself to redisplay the current offer. If the station returns a next ID, use `GET` again with that ID. The stock commands `CALLSIGN QUERY MSGS` and `CALLSIGN QUERY MSG ID` also work directly. A directed response matching the request is displayed in the console and saved under the verified operator’s Personal Mail as read. Stock JS8 provides no request ID on the air, so the worker matches the reply by station, local callsign, and the transmit window.

### Automatic pickup of advertised JS8 mail

On a JS8Call port, enable **Automatically pick up advertised JS8 mail** to retrieve messages advertised to the BBS station callsign for its verified Personal Mail account. It defaults off and the worker rereads the checkbox as it runs. A directed heartbeat ACK/SNR or mailbox offer with an ID can trigger `QUERY MSG <id>`. An offer without an ID triggers `QUERY MSGS` first. If a successful retrieval advertises a next ID, the worker can request it in turn. It uses the existing radio readiness checks, honors Listen only, and saves automatic pickups unread. Manual `GET` still marks the saved message read. Requests are suppressed for ten minutes after submission and for a day after successful storage of that ID. An in-flight reply can still be saved after pickup is turned off.

### Local JS8 replies for sysops

In the JS8 Console, enter your BBS base callsign followed by a query. For example, `KO4YAW BULLS?` lists recent bulletins, `KO4YAW BULL AREAS?` lists shared areas and `KO4YAW BULL 124?` reads an article. Only your session sees the `[LOCAL KO4YAW]` response. No transmission is queued. Use `KO4YAW QUERY MSGS` and then `KO4YAW QUERY MSG 124` with the ID offered to your verified callsign. For actual local storage, omit the station prefix and use `MSG TO:`.

### JS8 Packet Bulletin queries

Under **Anything Goes BBS → Content & Services → Bulletins & microblog**, select the existing Packet Bulletin areas to expose over RF. All areas default off. The worker answers only directed, complete requests on a transmit-enabled JS8Call port. From a remote station or the JS8 Console, use `CALLSIGN BULL AREAS?` to discover the area tags available over JS8, `CALLSIGN BULL?` for the latest across enabled areas, `CALLSIGN BULL AREA?` for one area, `CALLSIGN BULL ID?` to read an article, or `CALLSIGN BULL [AREA] BEFORE ID?` to list older entries. Replace CALLSIGN with the BBS callsign and omit the brackets. Lists return up to three entries newest first. Use the last listed ID as the cursor when MORE appears on a bulletin list. The area-tag list uses MORE to indicate truncation. Every reply, including the receiving callsign, fits within 160 characters. Long articles return a preview from the first two nonblank body lines and a short `/b/ID` link. IDs are global bulletin IDs, separate from Personal Mail IDs and Packet area message numbers. The short link works for existing bulletins in enabled Packet Bulletin areas and preserves the normal WordPress sign-in requirement. RF access and web access are checked separately.

### JS8 multiband observations and filters

On the JS8 Received Map, **Heard within** selects 30 minutes or 1, 2, 6, 12 or 24 hours (default 24). It works with the band filters on local pins, station cards, activity, **Who heard us?** and orange PSK Reporter pins. Select **Heard Groups** to collapse or expand the table. The browser remembers both choices across refreshes and visits.

The map accumulates up to 24 hours of available PSK observations from scheduled fetches, capped at 4,096 records. Longer windows fill as reports arrive. Changing the filter makes no external request. Terminal WHOHEARD and route evidence still use one hour.

The Received Map retains the latest grid-bearing observation per callsign, port and band for 24 hours (subject to the existing bounded snapshot). Historical records with frequency are classified automatically; records without frequency are unknown, never assigned the current radio band. Local RF marker colors identify the latest visible band's observation at a shared grid; the popup contains all selected band/port observations at that grid. Orange Who Heard Us pins remain source-distinct, and purple identifies the local BBS. Band checkboxes, Select all, Clear all, and Current radio bands only filter local pins, cards, activity, the Who Heard Us report list and the optional orange PSK Reporter layer together. Current radio bands only uses the union of connected ports with fresh dial-frequency responses; if no known band is available, it shows no remote markers. Preferences persist in the browser. The local BBS pin remains visible.

Station cards retain Band, Frequency, Grid, Addressed to, Port, Local SNR and Received. When the BBS and remote station have valid Maidenhead locators, Distance appears between Port and Local SNR in rounded miles and kilometers. Local RF and orange PSK Reporter popups show the same approximate great-circle distance from the configured BBS grid to the reported remote grid center. Four-, six- and eight-character locators are accepted. If either grid is missing or invalid, distance is omitted; no callsign or address lookup is performed. Distance is not a measured RF path length and does not change terminal commands or band filters.

At the Node use `JS8 WHOHEARD` for all bands or `JS8 WHOHEARD 20M` for both local HEARING and cached PSK Reporter observations on 20m. In the console use `WHOHEARD` or `WHOHEARD 40M`. Also use `JS8 HEARD XX9XXX 20M` and `JS8 ROUTE XX9XXX 40M` (omit JS8 in the console). Bare HEARD retains the latest-report behavior. Bare ROUTE considers all bands, keeping relay evidence on the same channel. A web route lookup accepts the same callsign and optional band. These lookups are read-only, do not retune or transmit, and do not trigger PSK Reporter retrieval. PSK Reporter remains opt-in with a six-minute minimum fetch interval.

The JS8 worker polls the stock JS8Call read-only RIG.GET_FREQ API every 15 seconds, even on Listen only ports, and accepts the matching RIG.FREQ response. A stale or disconnected port is unavailable. Map refreshes update the filter about every 30 seconds. A map query or message on a different or unknown selected radio band displays a warning and asks for confirmation in the browser. It does not retune the radio or guarantee the destination is still reachable. Verify the selected port and dial frequency before sending.

### Optional radio activity archive

Optional private [Radio Activity Log](reference/radio-activity-log.md) records JS8 modem API observations independently of the bounded map and monitor. Enable per JS8Call, JS8Net or JS8Modem radio port (off by default); RX, TX, radio events, overheard traffic and decoded content have independent controls. Administrators can filter, export CSV and print the logbook, select UTC/local/IST reporting, inspect storage and write health, and configure retention (365 days by default, 0 indefinite). TX requests are not confirmed RF transmissions; actual modem events are separately labeled and missing data is not guessed. AX.25/IP and Telnet traffic are excluded. The archive is not a guaranteed complete RF capture or a certification of regulatory compliance.

### JS8 heartbeat observations

The JS8 Console with `DEBUG ON` and MON display manual and scheduled heartbeat requests, matching API responses and possible subsequent TX.START/TX.FRAME/TX.END events with heartbeat text context. An API response or TX event is not remote reception or proof of the specific RF content. The JS8 Console defaults to UTC. Enable **Show local time in JS8 Console** on the JS8 port card to use the WordPress site timezone, including daylight saving time. Reopen the console to apply the preference. MON and stored activity timestamps remain unchanged.

The worker retains one pending manual or scheduled heartbeat when JS8Call is busy, in the 30-second transmit cooldown, disconnected, or a readiness check times out. It retries at five-second intervals (or after the cooldown), with a five-minute limit. A manual and scheduled request can coalesce. The next scheduled interval begins at the scheduled API submission attempt rather than the original due time; expired or cancelled scheduled requests start a new interval. An off-cycle manual send preserves the existing schedule unless it satisfies an already-due request. No catch-up burst or automatic repeat of an attempted API write occurs. Listen only, disabled/changed ports, invalid identity/grid and JS8Call native HB/HBACK or TX-disabled settings still prevent submission.


### Sysop radio controls

The JS8 Console and each existing JS8Call port card expose the same sysop-only live radio controls. In the console enter:

- `RIG STATUS` (response ownership, allowlist confirmation, station, native AUTO/HB controls, mail and query settings, frequency, PTT, TX queue, modem configuration and speed), `VERSION`, and `HB STATUS` (BBS scheduler due time, pending retry and transmission hold).
- `FREQ [Hz]`, `BAND [40m]`, `OFFSET [Hz]` (500–2500), and `SPEED [NORMAL|FAST|JS8 40|SLOW|JS8 60]`. Without arguments these show current values. BAND uses the editable per-port band=Hz presets; verify the selected frequencies for your station. Frequency and JS8Call speed writes are checked by a fresh correlated modem readback. On JS8Modem, SPEED changes the BBS transmit speed only; all supported receive modes remain enabled. See the JS8Modem section.
- `FREE` (recently unoccupied audio segments), `FILTER [ON|OFF|center width]` (software filter), and `GROUPS [ADD @GROUP|@GROUP ...|CLEAR]` (replace subscribed groups or inspect with no argument). JS8Modem additionally supports `GROUPS REMOVE @GROUP` and keeps the list in the BBS per port.
- `HALT` stops TX and holds BBS-originated transmissions; `TUNE ON` starts tuning only with idle, transmit-enabled modem and native automatic controls off; `TUNE OFF` stops tuning. The per-port TUNE timeout defaults to 20 seconds and accepts 5–30 seconds. The worker attempts the stop at timeout, on graceful shutdown, and after reconnection/restart if unconfirmed. A network or modem failure can prevent immediate RF stop; the modem's own tune safety limit and physical radio controls remain essential.
- `RIG RESUME` releases the persistent BBS transmit hold once the modem is idle; it does not turn on native TX if it was disabled. HALT and TUNE leave BBS TX held until explicitly resumed. Frequency/speed changes with an uncertain readback also hold TX. Listen only still prevents TUNE ON and automatic BBS TX.

Use the separate live control form on the port card (first save any configuration or preset changes). Refresh after the command to see the correlated result; a queued command does not mean the modem executed it. Console results are restricted to the requesting sysop, and automatic stop results to sysops. The BBS remains responsible for native heartbeat requests and automatic replies; no control changes JS8Call's native HB timer or HBACK.

The Received Map shows the fresh current dial frequency in MHz next to each port's current band above the map. A stale or disconnected port is not shown as live.

### Directed receive protection

On JS8Call TCP port cards, **Enable directed receive protection** defaults ON (including existing ports with no saved value); **Directed receive protection (slots)** defaults to 6, selectable 1–12. Directed heartbeat replies (`HEARTBEAT SNR`), including mail offers, neither start nor extend the timer. They leave existing protection intact. Other directed headers addressed to the local callsign start a receive window even in early RX.ACTIVITY frames. Unambiguous subsequent frames extend it. Durations use the decoded submode: Normal 15s, Fast 10s, JS8 40 6s, Slow 30s, JS8 60 4s per slot (unknown speed uses 30s). Caller queries and MSG/QUERY requests also reserve a window at submission and extend it during observed TX through TX.END. For Normal, six slots means 90 seconds.

The worker defers scheduled/manual heartbeats, unrelated automatic replies, caller transmissions and automatic pickup; short-lived automatic replies may expire rather than transmit stale data. A complete request from the sole protected peer may receive its normal directed query/mail response or stored-mail ACK if ready. Multiple protected peers or incomplete activity prevent that exception. An accepted caller transmission held by protection may remain queued up to ten additional minutes, with authorization, endpoint and readiness rechecked before submission. The heartbeat retry deadline remains five minutes. HALT and TUNE OFF remain available; TUNE ON is blocked during protection. RIG STATUS shows protection and remaining time; use MON or `DEBUG ON` to see the start, changes, deferred requests and end. This is a BBS-side guard, not channel-busy detection or a guarantee of receiving every frame; it cannot undo a modem submission or prevent native/manual JS8Call TX. Keep native HB scheduling and HB ACK off. Follow the selected ownership mode for AUTO. JS8Net observes receive protection only; all transmit actions remain unavailable.

### JS8 microblog publishing and reception

Under **Anything Goes BBS → Content & Services → Bulletins & microblog → Microblog Posts**, enable microblog storage and local publishing and save. The BBS creates the ordinary Packet Bulletin area `MICROBLOG` (display name Microblog Posts) if it does not already exist. Existing rows, numbering, display name and radio-read settings are preserved; a disabled area is not silently re-enabled. On each desired JS8Call TCP **Ports & Radio → Radio ports** card, check **Receive microblog posts into MICROBLOG** and set the group (default `@BLOG`). Both switches default off; both must be enabled. No subscription is added automatically. Listen only works; settings are reread by the worker.

The PHP adapter accepts complete ham-microblog `POST TIMECODE TEXT` and `POST AUTHOR TIMECODE TEXT` envelopes addressed to the configured group or local station callsign. The reference decimal timestamp mapping is 1–9→A–I, 0→J; the ten-character timestamp must be numeric after decoding, with no more than five minutes of future skew. Incomplete frames, `POST?`, ordinary group chat, self-transmissions, unrelated destinations and invalid or ambiguous post formats are not stored. The receiver permits printable ASCII text up to 1,024 bytes and rejects missing-frame markers. Original author plus original UTC timestamp form a stable unique bulletin BID; repeated or relayed copies on any port or band do not allocate another bulletin number. Conflicting bodies for the same identity are rejected and logged, never overwrite the original. The original post date, receiving time, transmitting callsign, destination, port, band and available frequency are preserved in the ordinary bulletin record and message headers. RF author claims are not authenticated.

Read received posts in the existing web or terminal Packet Bulletin area `MICROBLOG`, with normal sign-in/unread rules. BULL and NNTP access remain separate settings. The console/MON reports stored posts, conflicts and failures. No new tables or Packet forwarding entries are created.

**Local posting:** Approved verified WordPress-linked bulletin senders can use the separate *Publish a microblog post* form on the bulletin compose screen or `BLOG POST MESSAGE` in Packet BBS or JS8 Console. Posts contain 1–120 printable ASCII characters, are converted to uppercase, and cannot contain the missing-frame marker `..`. The BBS stores the original timestamp and author; locally verified provenance is distinct from received RF claims. A failed announcement does not roll back the local post. Ordinary bulletin composition remains unchanged.

**Console commands:** `BLOG` (latest 30), `BLOG NEW` (latest unread), `BLOG BY CALLSIGN`, `BLOG READ ID` (area message number, marks read), `BLOG POST MESSAGE`, `BLOG QUERY` (configured group), `BLOG QUERY CALLSIGN` (direct), `BLOG QUERY TARGET AUTHOR` (named author), `BLOG HELP`. Local reading does not require RF permission. Query transmission uses existing verified station identity and port permissions; it is not scheduled automatically.

**Sysop:** On each JS8Call port, separately opt in to local announcements, directed POST? replies, group POST? replies, and sharing received named-author posts. All four default off. Automatic RF activity also requires master storage, port reception, modem identity and transmit readiness; replies require Conservative with AUTO off or confirmed BBS-managed ownership. Local station posts announce as `@BLOG POST TIMECODE TEXT` (configured group). A bare POST? requests the station's latest locally authored post; a named POST? asks for that author's latest stored post (other-author sharing requires opt-in; RF author claims are unverified). Replies are addressed to the requester, retain the original author's timestamp, and add the author's callsign when different from the transmitter. Group replies wait a random 1–3 slots; at most one reply is queued per 120 seconds per port. No reply for missing or over-length posts. All submissions follow existing modem preflight and directed receive protection.

`BLOG STATUS`, `BLOG QUEUE`, `BLOG ANNOUNCE ID`, `BLOG HOLD`, `BLOG RESUME` are sysop-only console commands for the selected port. Hold blocks automatic replies and queued announcements before modem submission; it does not recall submitted RF traffic or block ordinary operator commands. ANNOUNCE retries a locally authored station post using normal TX permissions, not a third-party rebroadcast. A post is saved locally even when no unique eligible port/queue is available. Third-party reposts require the separate policy below.

### Microblog redistribution

**Ports & Radio → Radio ports → JS8Call → Microblog redistribution** defaults to **Off**. Enable MICROBLOG storage and port reception first. Configure an explicit list of original author callsigns. Choose **Sysop BLOG REPOST only** for manual review or **Automatic new posts and sysop BLOG REPOST** for unattended operation. RF identities remain unverified. An empty allowlist cannot enable redistribution.

A verified station sysop can inspect `BLOG READ ID` and issue `BLOG REPOST ID` on the receiving port. `BLOG ANNOUNCE ID` remains for local station posts. Use `BLOG STATUS` for limits, `BLOG QUEUE` for pending manual requests and `MON` for worker activity. `BLOG HOLD` stops new repost submissions until `BLOG RESUME`. A submission already at the modem cannot be recalled.

| Per-port limit | Default | Range |
|---|---:|---:|
| Maximum original post age in hours | 24 | 1–168 |
| Minimum minutes between attempts | 30 | 1–1,440 |
| Attempts in the previous hour | 2 | 1–20 |
| Attempts in the previous 24 hours | 6 | 1–100 |

Only original RF posts received directly from an allowed author on the configured group and port qualify. The BBS keeps the original author and timecode in `POST AUTHOR TIMECODE TEXT`. It excludes local posts, directed replies, already relayed posts and bodies over 120 characters. Entering a third-party POST envelope directly in a group send is blocked. Named-author `POST?` replies retain their separate controls.

Automatic mode considers newly stored posts only. One candidate per port waits at least 60 seconds for an idle radio and expires after five minutes. There is no backlog replay. Manual and automatic reposts share the same limits, worker preflight, radio holds and receive protection. A site-wide reservation permits one attempt per original author and timestamp across ports during the seven-day eligibility horizon. An uncertain socket write consumes the attempt.

### Internet mail and attachments

An approved caller with Permit Email and the sysop's ISP sender authorization
can enter `SP SMTP:recipient@example.org` at the Packet BBS prompt, supply a
subject and text, and finish as for ordinary Personal Mail. `LP` and `RP number`
list and read ISP messages delivered to your own mailbox; a shared provider
mailbox may route different Internet addresses to different callers. Use the
normal reply procedure to answer an Internet sender. Terminal submissions are
text only. For incoming attachment bytes or outgoing attachments, use browser
Personal Mail or an authenticated POP3S/SMTP email client. Up to three files
totaling 1 MiB are supported; files do not travel by Packet, JS8 or QWK.

**Expanded archive listing:** `BROWSE ID [page]` supports ZIP, TAR, TAR.GZ/TGZ, TAR.BZ2/TBZ2, TAR.XZ/TXZ, 7z, RAR, ARJ, LHA/LZH and extended TAR where the server has the relevant optional decoder. Archive data is never extracted. An unavailable decoder, bad archive, timeout or limit produces an unavailable listing; normal download access still applies.

**Private QWK:** `QWK PRIVATE ON` includes owned unread FTN NetMail along with permitted Packet Personal Mail. Reply to its original conference-0 reference after successful packet acknowledgment; the stored FTN sender and origin address determine the reply route. Never change the reference to redirect the reply. QWKnet federation private messages are separate from RF and FTN mail; configured users use the browser WordPress profile QWKnet mail page.

### JS8Modem authenticated RF backend

With `DEBUG OFF`, the JS8Modem Console shows complete unverified observations once, identifiable incomplete observations, and heartbeat or CQ frames. Available estimated RF frequency (`freq~`) and decoded audio offset remain visible in Hz; when RF frequency is unavailable, a recent dial value (`dial~`) is shown if available. `DEBUG ON` shows individual frames and modem reasons in `RX OBS`, including `missing_slot` or `integrity_not_available`. `MON` retains the full observations regardless of Console settings. The dial is from a correlated poll at most 45 seconds old; estimated RF is dial plus offset, so both are approximate rather than frame-time measurements. Missing values are omitted. Observations do not establish message integrity or sender identity.

JS8Modem transmit holds show their cause and UTC start time in RIG STATUS, HB STATUS and the port card; older holds without a recorded reason remain unknown. For an interruption or worker shutdown during uncertain TX, the BBS can automatically release its hold after the port's recovery delay (default 5 minutes, 1–1440) while repeated authenticated TX status snapshots show the same modem instance and workload generation idle, and separate rig readings report online and PTT off. Busy, unavailable or unsupported status, a disconnect, changed instance or workload, or an active radio control restarts or prevents recovery. While the modem is disconnected or still authenticating and discovering capabilities, the hold reports that recovery capability is being checked. Once the modem is ready, the status and monitor report whether TX.GET_STATUS is unsupported, or automatic recovery is waiting for eligible stable-idle and rig-PTT-off checks; the start of valid stable checks is reported when available. Older modems without TX.GET_STATUS require manual recovery. Manual HALT, tuning, uncertain radio controls and unknown holds require manual recovery. Status readings are separate point-in-time observations: they neither reserve the transmitter nor prove physical unkeying; coordinate other transmitters and rig controllers. Interrupted transmissions are not replayed and their remote delivery remains unknown.

JS8Modem is the third interchangeable JS8 backend, using an authenticated newline-delimited JSON v1 API over a private loopback SSH tunnel. Existing JS8Call functionality and JS8Net receive-only behavior remain unchanged. The JS8 worker reuses the BBS permissions, TX scheduler, verified-message application handlers, routing and tracking. Checksum-verified `RX.DIRECTED` events enter message handlers. A decoded normal heartbeat frame is a separate exception: when Auto Respond to Heartbeats is enabled, the BBS may queue an SNR reply under its existing controls. This frame is not message-checksum verified and does not prove the sender's identity. A separate BBS path accepts complete checksum-less direct SNR?, INFO?, GRID?, STATUS?, HEARING? and AGN? queries under existing reply controls; SNR and HEARTBEAT SNR reports remain unauthenticated, and a matching ACK is only a possible ACK, not delivery confirmation. On JS8Modem ports, structurally complete SNR?, INFO?, GRID?, STATUS? and HEARING? requests to subscribed groups can receive BBS replies when automatic query replies and the applicable port policies permit. The BBS ignores these queries for unsubscribed groups; AGN? and special addresses retain their separate rules. The modem must report a structurally complete observation; custom-group decoding may require a JS8Modem update. No message checksum applies to these queries, and sender identity is not authenticated. A bare QUERY MSGS request with the modem's explicit bare_query_msgs marker may enter the BBS mailbox-list path under JS8 Mail and RF Pickup, identity, response-ownership, receive-protection and pickup-preference controls. It is not checksum-verified and does not authenticate the sender. Other missing-checksum events, incomplete or ambiguous frames, and checksum mismatches cannot enter these paths. For JS8Modem, the BBS stores up to 16 group subscriptions per port; verified eligible group mail also requires enabled rules and each recipient's opt-in. `TX.QUEUED` is queue acceptance, `TX.START` is modulation start and `TX.END` is modem completion, not remote delivery. Cancellation/error and connection loss leave delivery unconfirmed when appropriate; no attempted write is replayed.

JS8Modem reports `unsupported_character` when a TX request contains a character it cannot accept, and `message_cannot_be_encoded_losslessly` if frame construction cannot preserve the normalized text. These failures do not establish transmission or delivery; correct the text before making a new request. Unknown modem error details remain redacted.


JS8Modem receive observations with a resolved callsign and SNR update the per-band recent-heard list used for `HEARING?` and `QUERY CALL`. A later observation without a grid refreshes an existing map station on the same known band; it does not create a position. Incomplete HEARING reports may retain whitespace-terminated callsigns from the received prefix and are marked partial; an unterminated last token is omitted. These reports remain unverified. Checksum-verified direct `QUERY CALL` requests with one valid target use the existing BBS query controls; subscribed-group query rules are unchanged. The optional radio archive retains the modem observation type, reason and available receive metadata under its existing RX, overheard and content settings; its correlated dial and derived frequency are approximate.

JS8Modem treats structurally complete checksum-less heartbeat mail offers and mailbox YES/NO replies as unverified. When automatic JS8 pickup is enabled for the BBS station, an eligible heartbeat offer queues a pickup using the existing identity, privacy, readiness, deduplication and transmit controls. Complete checksum-less WX?, BULL and microblog POST/POST? text may enter only their enabled BBS services; incomplete, ambiguous and failed-checksum messages cannot. RX BUFFERS reports recent modem assembly progress (frame counts), not an authoritative live inventory. When BBS INFO or STATUS text is empty, JS8Modem replies use ANYTHING GOES BBS or ONLINE respectively.

For JS8Modem heartbeats and eligible BBS heartbeat replies, the worker selects a 500–950 Hz audio offset from recently decoded frame activity (30 seconds, 50 Hz separation), falling back to 500 Hz if every candidate is occupied. The offset applies only to that transmission; it does not change the dial or default TX offset. Decoded activity does not establish a clear frequency. The monitor reports the selected offset and fallback. Normal heartbeat frames display as observations and can trigger the separately enabled BBS heartbeat reply; alternate CQ frames are labeled CQ and do not. This exception does not verify message checksums or authenticate callsigns.

Use `PORTS`, `MON 8`, `JS8 CONSOLE 8`, `TRACK`, and sysop `RIG STATUS`, `FREQ`, `BAND`, `OFFSET`, `SPEED` (Normal/Fast/Slow), `HALT` and `RIG RESUME`, substituting the configured logical port. JS8Modem API v1 has no native TUNE, FILTER, FREE text or group subscription controls. HALT requests cancellation of the correlated BBS request and holds BBS TX. After connection loss during a request, eligible interruption holds can recover automatically as described above when the modem supports TX.GET_STATUS. Otherwise reconcile or cancel the request and verify the modem before manual resume. A terminal event or absent request does not prove delivery. No automatic retransmission occurs.

For JS8Modem, `SPEED NORMAL` (A/0), `SPEED FAST` (B/1) and `SPEED SLOW` (E/4) set the BBS transmit speed only. All three supported receive modes (Normal/A, Fast/B and Slow/E) remain enabled concurrently, independent of the selected TX speed. `SPEED` and `RIG STATUS` show the selected TX speed and confirmed RX modes. The BBS starts with Normal TX on each worker start, retains the per-port selection across API reconnects, and sends the selected mode in each `TX.SEND`; a speed change does not retune the receive decoder or alter an already queued transmission. After authentication, the adapter enables all supported receive modes if needed and verifies the modem readback before becoming ready. If later status reports a restricted mask, the connection is closed and the receive modes restored on reconnect; existing uncertainty/hold protections still apply. No upstream code or dependency change is required.
