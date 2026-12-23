# Anything Goes BBS development TODO

## 1. JS8 development

- [ ] **7. Thin RF backend** — Partially implemented. JS8Call remains the modem.
  - [ ] **7D** — Defer backend abstraction and adapter refactoring.
  - [ ] **7E** — Defer native modem work.
- [ ] **8. JS8Net headless operation** — **On hold.** Complete audio capture, headless radio operation and automatic SSH tunnel management.

## 2. Packet radio and forwarding

- [ ] **9. NET/ROM over KISS** — Extend NET/ROM networking to physical RF packet ports.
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

## 8. FidoNet file echoes

- [ ] **31. File-echo distribution policies** — Further scope, deferred pending authorization: reconstruction/backfill of legacy received TIC provenance; earlier imports without retained metadata are not redistributed automatically.
- [ ] **32. FileFix** — Further scope, deferred pending authorization: dedicated outbound FileFix client/admin panel for upstream requests.
- [ ] **35. TIC Replaces handling** — Further scope, deferred pending authorization: wildcard Replaces or broader replacement rules; no arbitrary remote file deletion.

## 9. Caller file system

- [ ] **36. Terminal file uploads** — Further scope, deferred pending authorization: direct ZMODEM uploads; existing ZMODEM downloads remain supported.
- [ ] **38. Archive browsing** — Further scope, deferred pending authorization: other archive formats.

## 10. QWK and offline mail

- [ ] **40. Terminal REP uploads** — Further scope, deferred pending authorization: direct ZMODEM uploads. ZMODEM downloads remain supported.
- [ ] **41. Private QWK mail (Packet Personal Mail)** — Further scope, deferred pending authorization: new private messages composed offline, FidoNet NetMail, ISP and JS8-specific offline replies. Existing online paths remain available.
- [ ] **42. QWKnet federation (Synchronet HTTPS node)** — Further scope, deferred pending authorization: automatic polling, serving as a QWKnet hub, private federation mail, file/voting exchange, and UTF-8/QWKE support. Live hub interoperability is testing, not unfinished implementation of the current scope.
