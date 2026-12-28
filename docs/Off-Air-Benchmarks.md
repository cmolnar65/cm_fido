# Off-air RF and AX/IP benchmarks

Run from a checkout with PHP CLI. The benchmark imports production protocol functions without starting the worker entry points. Every transmit sink is an in-memory callback. All spool activity uses a new private temporary directory. You can select another filesystem for the spool by setting `TMPDIR`.

```sh
php scripts/benchmark-off-air.php --iterations=200 --revision="$(git rev-parse --short HEAD)" > baseline.json
php scripts/benchmark-off-air.php --iterations=200 --revision="$(git rev-parse --short HEAD)" --compare=baseline.json --tolerance=0.35
```

Use the same host, PHP, filesystem, iteration count and fixture version across runs. Each operation receives five warm-up iterations. The report contains median and 95th-percentile latency in microseconds, operations per second and the remaining spool file count. The comparison exits with failure when a path exceeds the selected relative p95 latency tolerance or loses more than that fraction of throughput. Repeat a comparison on an otherwise idle host to separate machine load from a reproducible change. Automated smoke testing checks correctness and spool drain. The lab figures are a reference for the fixture, separate from live RF timing.

| Fixture path | Initial median (µs) | Initial p95 (µs) | Operations/s |
| --- | ---: | ---: | ---: |
| AX/IP receive, FCS and address validation | 20.61 | 71.06 | 29,285 |
| KISS connected receive, transmit and acknowledgment | 2.29 | 3.34 | 302,543 |
| NET/ROM learning and NODES generation | 170.12 | 339.41 | 4,812 |
| AX/IP durable spool stage and retirement | 4,644.30 | 6,941.47 | 202 |
| FBB forwarding payload B1 encode/decode | 1,024.70 | 1,604.68 | 902 |

Initial reference run used 200 iterations on the development Linux x86-64 host with PHP 8.4.27. The spool drained to zero. Use a fresh baseline from your own machine for comparisons.
