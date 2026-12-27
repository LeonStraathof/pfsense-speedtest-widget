# Speedtest.net dashboard widget for pfSense

This widget replaces the legacy `speedtest-cli` widget originally created by Alon Noy with the official Speedtest CLI from Ookla (`speedtest.net`). Unlike the unmaintained unofficial Python `speedtest-cli` (which only lists 10 servers and often produces inaccurate results on fast connections), the official Ookla CLI provides accurate multi-connection throughput measurements, bufferbloat latency, packet loss, and full server selection.

![Screenshot](https://github.com/LeonStraathof/pfsense-speedtest-widget/blob/main/image.png?raw=true)


## Features
- **Full Ookla CLI Metrics:** Idle Latency (`ms`, `Jitter`, `Low/High`), Download & Upload (`Mbps`, transferred data in `MB`, loaded `IQM` latency & `Jitter`), and `Packet Loss (%)`.
- **Dual-Stack Protocol Selector:** Choose between `Auto (Prefer IPv6)`, `Force IPv4`, and `Force IPv6` (binds `--ip` directly to the active WAN address).
- **Route Visibility:** Displays an `[IPv4]` / `[IPv6]` badge alongside `Client IP -> Server IP`.
- **Server Selection & ISP Exclusion:** Interactive dropdown of nearby servers sorted by ping latency, plus an optional `exclude_id` parameter for automated runs to skip your own ISP's server.
- **CLI / Cron Mode & Telemetry Export:** Supports headless execution via PHP CLI (`php -f`) for scheduled cron jobs. Atomically exports Prometheus metrics to `/var/tmp/node_exporter/speedtest.prom` and logs a summary line with the Speedtest.net result URL via `logger -t speedtest` (for Loki / Grafana / Telegram alerting).

## INSTALL

Go to https://www.speedtest.net/apps/cli, click **FreeBSD**, and check the latest package URL.

> **Note:** There is a known conflict between the unofficial `py*-speedtest-cli` / `speedtest-go` packages and the official Ookla CLI (`speedtest`). Remove any conflicting package first (`pkg delete -y py311-speedtest-cli` or similar). See: https://github.com/LeonStraathof/pfsense-speedtest-widget/issues/2

### 1. Install Official Ookla CLI (pfSense Plus 25.x / 26.x & FreeBSD 14 / 15 / 16)
Open **Diagnostics > Command Prompt > Execute Shell Command** and run:
```sh
pkg update && pkg install -y libidn2 ca_root_nss
URL="https://speedtest.net"
fetch --ca-cert=/usr/local/share/certs/ca-root-nss.crt -o /tmp/ookla-speedtest.pkg "\$URL"
env ABI=FreeBSD:15:amd64 pkg add -f /tmp/ookla-speedtest.pkg
rm -f /tmp/ookla-speedtest.pkg
speedtest --accept-license --accept-gdpr
```
*(Using `fetch` with `--ca-cert` and `ABI=FreeBSD:15:amd64` avoids `Unknown architecture 'x86:64'` and GlobalSign Root R46 SSL verification errors on pfSense 26.x / FreeBSD 16.)*

### 2. Install the Widget
1. Upload `speedtest.widget.php` via **Diagnostics > Command Prompt > Upload File** and move it into place:
   ```sh
   mv -f /tmp/speedtest.widget.php /usr/local/www/widgets/widgets/
   ```
   *(Tip: Alternatively, store `/usr/local/www/widgets/widgets/speedtest.widget.php` with permissions `0644` using the **Filer** package so it persists automatically across pfSense upgrades and config backups.)*
2. Go to **Status > Dashboard**, click **+**, add the **Speedtest** widget, and click **Save**.

## AUTOMATED CRON JOB & TELEMETRY (OPTIONAL)

You can schedule automated tests via **Services > Cron** using the built-in PHP CLI mode:
```sh
/usr/local/bin/php -f /usr/local/www/widgets/widgets/speedtest.widget.php <server_id> <protocol> <exclude_id> >/dev/null 2>&1
```
- `<server_id>`: `0` for auto-select, or a specific Ookla server ID.
- `<protocol>`: `auto`, `ipv4`, or `ipv6`.
- `<exclude_id>`: Optional server ID to skip during auto-selection (e.g. your own ISP's server).

**Example (Auto-select closest external server while excluding ISP server ID `1338`):**
```sh
/usr/local/bin/php -f /usr/local/www/widgets/widgets/speedtest.widget.php 0 auto 1338 >/dev/null 2>&1
```

Each run automatically writes Prometheus metrics to `/var/tmp/node_exporter/speedtest.prom` (`pfsense_speedtest_download_bits_per_second`, `pfsense_speedtest_upload_bits_per_second`, `pfsense_speedtest_ping_ms`, `pfsense_speedtest_jitter_ms`, `pfsense_speedtest_packet_loss_percent`, `pfsense_speedtest_last_run_timestamp_seconds`) and sends a structured log entry with the result URL via `logger -t speedtest`.

## UNINSTALL

1. Open **Diagnostics > Command Prompt > Execute Shell Command** and check the installed package name:
   ```sh
   pkg info | grep speedtest
   ```
2. Remove the package (use the exact package name from step 1):
   ```sh
   pkg delete -y speedtest-1.3.0.10-1.91a1041240
   ```
3. Go to **Status > Dashboard** and remove the **Speedtest** widget.
4. Delete the widget file:
   ```sh
   rm -f /usr/local/www/widgets/widgets/speedtest.widget.php
   ```
