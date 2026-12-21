# Anything Goes BBS development TODO

## 1. JS8 development

- [ ] **1. JS8 message routing** — Route messages through intermediate stations using hearing and reachability information.
- [ ] **2. JS8 relay management** — Define relay permissions and return paths, suppress duplicates and prevent loops.
- [ ] **3. Cross-callsign transmissions** — Allow authorized BBS users whose callsigns differ from the modem callsign to originate supported communications.
- [ ] **4. JS8 group mailbox delivery** — Receive group-addressed messages and distribute them to eligible local subscribers.
- [ ] **5. Microblog milestone C** — Add controlled third-party post rebroadcast, redistribution policies and duplicate protection.
- [ ] **6. Native JS8Call response ownership** — Resolve conflicts between native JS8Call automatic responses and BBS-managed acknowledgments and mailbox pickup replies.
- [ ] **7. Thin RF backend** — Move additional protocol handling into the BBS while retaining a lightweight radio interface.
- [ ] **8. JS8Net headless operation** — **On hold.** Complete audio capture, headless radio operation and automatic SSH tunnel management.

## 2. Packet radio and forwarding

- [ ] **9. NET/ROM over KISS** — Extend NET/ROM networking to physical RF packet ports.
- [ ] **10. Scheduled FBB forwarding over KISS** — Allow forwarding partners to use scheduled RF connections through KISS ports.
- [ ] **11. VARA HF mailbox forwarding** — Adapt existing FBB forwarding and queue management to connected VARA HF sessions.
- [ ] **12. Forwarding partner port selection** — Let sysops select the transport and physical port for each forwarding partner.
- [ ] **13. Shared HF transmitter coordination** — **On hold.** Prevent simultaneous transmissions by Dire Wolf and VARA HF when they share a radio.

## 3. BPQ IPv4 gateway

- [ ] **14. Dynamic AX.25 ARP** — Dynamically resolve IPv4 addresses to AX.25 destinations.
- [ ] **15. Connected-mode IPv4** — Transport IPv4 over connected AX.25 sessions.
- [ ] **16. IPv4 prefix routing** — Support network prefixes and transit routing beyond individual host routes.
- [ ] **17. AMPRNet 44ENCAP** — Add IP-in-IP encapsulation for AMPRNet connectivity.
- [ ] **18. SNMP** — Support network management and monitoring.

## 4. JNOS Convers integration

- [ ] **19. Native JNOS Convers worker** — Implement the Convers protocol in an independent worker using server-to-server TCP connections.
- [ ] **20. Convers channel mapping** — Map remote Convers channels to local BBS chat topics.
- [ ] **21. Convers user management** — Track remote presence, joins, departures and channel changes.
- [ ] **22. Convers messaging** — Support public and directed messages, reconnect handling and link status.
- [ ] **23. BPQ Chat to Convers bridge** — Add optional cross-network message exchange with identity mapping and loop prevention.

## 5. Winlink

- [ ] **24. Reverse RMS Relay SYNC** — Receive Relay-side updates and reconcile message states using message IDs.
- [ ] **25. Native Winlink Hybrid operation** — Add radio-only HF forwarding and Message Pickup Station routing when an interoperability path is available.

## 6. APRS

- [ ] **26. Associated position gating** — Include associated station position information when gating eligible traffic.
- [ ] **27. Configurable downlink paths** — Let sysops configure RF delivery paths for gated APRS traffic.

## 7. Internet mail

- [ ] **28. Shared inbound ISP mailbox** — Route messages retrieved from a shared upstream mailbox to individual BBS users.
- [ ] **29. Expanded attachment support** — Expand attachment handling for incoming and outgoing mail.

## 8. FidoNet file echoes

- [ ] **30. Automatic downstream file forwarding** — Forward received files and TIC records to configured downstream systems.
- [ ] **31. File-echo distribution policies** — Support per-downlink selection and independent delivery tracking. Preserve Origin, Path and Seenby.
- [ ] **32. FileFix** — Automate file-area subscription and unsubscription management.
- [ ] **33. File-echo rescan** — Allow authorized systems to request previously distributed files.
- [ ] **34. Transit-only file areas** — Forward files without publishing them in the local caller catalog.
- [ ] **35. TIC Replaces handling** — Give sysops control over replacement of previously received files.

## 9. Caller file system

- [ ] **36. Terminal file uploads** — Allow direct caller uploads through supported terminal transfer protocols.
- [ ] **37. Batch file selection** — Let callers select multiple files for a single download session.
- [ ] **38. Archive browsing** — Display supported archive contents before download.
- [ ] **39. New-files scan** — Display files added since the caller’s previous visit.

## 10. QWK and offline mail

- [ ] **40. Terminal REP uploads** — Support direct uploads of offline reply packets through terminal sessions.
- [ ] **41. Private QWK mail** — Include authorized personal mail in offline mail packets and support private replies.
- [ ] **42. QWKnet federation** — Exchange QWK message packets between participating BBS systems.

## 11. Terminal customization and doors

- [ ] **43. Custom menu trees** — Allow sysops to define arbitrary menus, commands and navigation structures.
- [ ] **44. Caller-specific menus** — Assign menu structures according to caller profiles and access levels.
- [ ] **45. Interactive ANSI editor** — Let sysops create and modify ANSI screens within BBS administration.
- [ ] **46. Expanded browser door support** — Extend browser-based door compatibility beyond the currently supported launchers.
