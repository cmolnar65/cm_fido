# Anything Goes BBS development TODO

## 1. JS8 development

- [ ] **7. Thin RF backend** — Partially implemented. JS8Call remains the modem.
  - [ ] **7D** — Common passive receive backend and observation processing implemented. **On hold pending JS8Modem API and separate BBS authorization:** share validated directed receive/mail/microblog processing, capability-aware transmit/control adapter and scheduling.
  - [ ] **7E** — **Separate project:** [JS8Modem](https://github.com/cmolnar65/JS8Modem), intended GPL-3.0 (initial LICENSE is AGPL-3.0; reconcile before implementation), headless JS8Core-based modem. Once ready, add a third BBS backend using its documented API; preserve JS8Call and JS8Net support, existing port preferences and host/port conversion. No standalone modem code inside the PHP plugin; separate BBS implementation authorization required.
- [ ] **8. JS8Net headless operation** — **On hold in favor of JS8Modem.** Preserve tested receive-only monitoring/assembly, driver policy retention and map/group history. Further verified directed-message and microblog receive, outbound TX, unattended services, sysop controls and SSH tunnel/headless work remain unimplemented for JS8Net; do not expand or fork JS8Net without explicit authorization. Audio capture and Port 8 production verification remain testing (#111).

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
