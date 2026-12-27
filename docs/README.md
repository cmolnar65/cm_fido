# Anything Goes BBS documentation

These guides follow `cmolnar65/cm_fido` on `develop`. The [0.5.8 tag](https://github.com/cmolnar65/cm_fido/tree/0.5.8) predates the unified mailbox and revised administration and terminal menus. Check the installed build revision when comparing screens.

For help inside the BBS, open **Help** on the home page or type `HELP TOPICS` at the interactive terminal node. The [terminal help reference](Terminal-User-Guide.md#find-help) lists the commands for each prompt.

## Callers

| I want to… | Read |
| --- | --- |
| Sign in, switch menus or use native commands | [Terminal User Guide](Terminal-User-Guide.md) |
| Read, reply to or forward messages | [Personal Mail](Unified-Mail.md) |
| Use JS8 on a configured port | [JS8 Console command reference, Word](Anything_Goes_BBS_JS8_Console_Command_Reference.docx) |
| Set up Winlink or check delivery | [Winlink user and sysop guide](Winlink-User-and-Sysop-Guide.md) |

## Station operators

- **Set up a station** with [Features and Functionality](Features-and-Functionality.md), [Installation](INSTALL.md) or [Upgrade from Fido Packet](Upgrade-from-Fido-Packet.md).
- **Find a setting** in the [WordPress administration map](WordPress-Administration.md) and [Web Sysop Guide](Web-Sysop-Guide.md).
- **Check a radio port** using [KISS and BPQtoAGW](reference/kiss.md), [JS8](reference/js8.md) or the [Radio Activity Log](reference/radio-activity-log.md).
- **Investigate forwarding** with [AX/IP persistence and isolation](AXIP-Persistence-and-Isolation.md), [timing and rollback](AXIP-Rollback.md) and the [FBB protocol](FBB-IPC-Protocol.md). The [BPQ configuration excerpt](reference/bpq32.cfg.example) is for comparison only.

## Development and historical records

Start with the [handoff](development/Anything_Goes_BBS_Development_Handoff_058.md), [TODO](development/TODO.md), [deferred work](deferred-roadmap.md) and [acceptance checklist, Word](development/Anything_Goes_BBS_0.5.3_Test_Checklist.docx). The checklist retains its historical filename and opens with current checks. [Plugin Check](development/Plugin_Check.md) is run separately on request.

For design comparisons see [LinBPQ](MissingBPQ.md) and [Wildcat!](Wildcat-3x-Gap-Analysis.md). The [0.5.3 draft release notes](Release-Notes-0.5.3.md) and [independent distribution review](Independent-Distribution-Cleanup.md) preserve earlier decisions.
