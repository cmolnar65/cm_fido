<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    defined('ABSPATH') || exit;
}

/** Native wire text must also work in the standalone terminal without WordPress. */
final class CM_FIDO_Native_Help
{
    public const NODE_HELP = 'BBS FIDO SETTINGS MAIL NEWMAIL CONNECT BYE CLR INFO NODES LINKS PORTS ROUTES USERS MHEARD MHU MON JS8 STATS VERSION';
    public const BBS_DIRECTORY = 'BBSLIST callsign or country [page] - Search the published F1OYP World BBS Directory';
    public const MAIL_HELP = [
        'A - Abort pending output',
        'MAIL - Unified Inbox and Sent Mail',
        'AREAS - List enabled bulletin areas',
        'AREA tag - Select an area; AREA - returns to personal mail',
        'B - Log off',
        'CMSPASS - Winlink credential settings location',
        'HOMEBBS - View your home BBS',
        'WP name or callsign - Search White Pages',
        'SWP n - Compose personal mail to a White Pages result',
        'INFO - Show station information',
        'I call - Search the white pages by callsign, with optional wildcards (pending)',
        'I@ bbs / IZ zip / IH route - Search by BBS, postcode, or hierarchical route (pending)',
        'K n / KM - Delete personal mail by number or delete your read personal mail',
        'L [n or n-n] / LR - List the current area or personal inbox; LR sorts oldest first',
        'LL n - List one message',
        'LP / LM - List personal mail; LB lists the selected bulletin area',
        'ANSI area lists: number, * unread, sender, UTC date/time, subject when space permits',
        'LN LY LH LK LF L$ LD - Filter by message status (pending)',
        'N [name] / NAME [name] - View or set your packet profile name',
        'NODE - Return to the node prompt',
        'OP n - Set the number of lines per page (pending)',
        'PASS - Set your BBS password (pending)',
        'POLLRMS - RMS status; sysop CLI polls support sanitized notice diagnostics',
        'QWK DOWNLOAD [ZMODEM|YMODEM] - Download offline mail; QWK UPLOAD [YMODEM|ZMODEM] - Upload REP; QWK HELP lists all commands',
        'Q [location] / QTH [location] / ZIP [postal code] - View or set packet profile details',
        'R n - Read in the current area or inbox; RP n always reads personal mail',
        'READ name - Read a file (pending)',
        'S - Compose in the current area or inbox',
        'SP [call[@route]] - Send personal mail; SB [@route] posts to the current area',
        'SP SMTP:address - Authorized Internet text mail. Use web Personal Mail or POP3S/SMTP for attachments.',
        'SR n [@route] - Reply in the current area or inbox; SRP n replies to personal mail',
        'REPLY n [@route] - Reply privately to the sender of a bulletin in the current area',
        'End a draft with /EX or Ctrl-Z. /ABORT cancels it.',
        'X - Toggle expert mode for this session (no automatic menus)',
        'YAPP - Download a file using YAPP (pending)',
    ];
}
