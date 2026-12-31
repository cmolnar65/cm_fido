# Anything Goes BBS documentation

These guides cover the [Anything Goes BBS 0.6.1 release](https://github.com/cmolnar65/cm_fido/tree/0.6.1). Some pages also cover features on `develop`. Compare the installed Git revision in the BBS footer or with terminal `VERSION`.

For help inside the BBS, open **Help** on the home page or type `HELP TOPICS` at the interactive terminal node. The [terminal help reference](Terminal-User-Guide.md#find-help) lists the commands for each prompt.

## Callers

| I want to… | Read |
| --- | --- |
| Sign in, switch menus or use native commands | [Terminal User Guide](Terminal-User-Guide.md) |
| Read, reply to or forward messages | [Personal Mail](Unified-Mail.md) |
| Find a BBS by callsign or country | [World BBS Directory and terminal command](Terminal-User-Guide.md#world-bbs-directory) |
| Use JS8 on a configured port | [JS8 Console command reference, Word](Anything_Goes_BBS_JS8_Console_Command_Reference.docx) |
| Play Signal Fleet on web, terminal or JS8 | [Signal Fleet](Terminal-User-Guide.md#signal-fleet) |
| Set up Winlink or check delivery | [Winlink user and sysop guide](Winlink-User-and-Sysop-Guide.md) |

## Station operators

- **Set up a station** with [Features and Functionality](Features-and-Functionality.md), [Installation](INSTALL.md) or [Upgrade from Fido Packet](Upgrade-from-Fido-Packet.md).
- **Find a setting** in the [WordPress administration map](WordPress-Administration.md) and [Web Sysop Guide](Web-Sysop-Guide.md).
- **Check a radio port** using [KISS and BPQtoAGW](reference/kiss.md), [JS8](reference/js8.md) or the [Radio Activity Log](reference/radio-activity-log.md).
- **Review a partner’s FBB activity** or approve a [World BBS Directory](Web-Sysop-Guide.md#world-bbs-directory) update from WordPress. See [partner history](Web-Sysop-Guide.md#packet-report) for the FBB activity filters.
- **Investigate forwarding** with [AX/IP persistence and isolation](AXIP-Persistence-and-Isolation.md), [timing and rollback](AXIP-Rollback.md) and the [FBB protocol](FBB-IPC-Protocol.md). The [BPQ configuration excerpt](reference/bpq32.cfg.example) is for comparison only.

## Development and historical records

Use the [development handoff](development/Anything_Goes_BBS_Development_Handoff_058.md#current-source-and-verification) for the current `develop` checkpoint, tagged package status and installed-station evidence. The [TODO](development/TODO.md) and [deferred roadmap](deferred-roadmap.md) track open work. The [Word acceptance checklist](development/Anything_Goes_BBS_0.5.3_Test_Checklist.docx) opens with current Signal Fleet, Health FTN and forwarding checks and retains the historical filename. Use the [Plugin Check runbook](development/Plugin_Check.md) for package audits.

For design comparisons see [LinBPQ](MissingBPQ.md) and [Wildcat!](Wildcat-3x-Gap-Analysis.md). The [0.5.3 draft release notes](Release-Notes-0.5.3.md) and [independent distribution review](Independent-Distribution-Cleanup.md) preserve earlier decisions.
