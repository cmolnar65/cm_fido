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

## 9. Caller file system

- [ ] **38. Archive browsing** — ZIP and bounded TAR/TAR.GZ/TAR.BZ2 metadata implemented; further formats (TAR.XZ, 7z, RAR, ARJ, LZH and extended TAR) remain unimplemented. No additional runtime dependencies authorized.

## 10. QWK and offline mail

- [ ] **41. Private QWK mail** — New private Packet/ISP/FTN messages and owned ISP/JS8 pickup replies implemented; FidoNet NetMail inbox export and referenced NetMail replies remain to implement.
- [ ] **42. QWKnet federation** — Opt-in hourly node polling implemented; hub service, private federation mail, file/voting exchange and UTF-8/QWKE remain to implement. Live interoperability remains separate testing.
