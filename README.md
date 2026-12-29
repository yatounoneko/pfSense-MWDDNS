# pfSense-MWDDNS

**Multi-WAN Dynamic DNS for pfSense.** Monitors multiple WAN interfaces and
keeps DNS A/AAAA records in sync automatically across several DNS providers.

The native pfSense DDNS client cannot publish multiple A/AAAA records for the
same hostname at once. MWDDNS solves that: each rule watches as many WAN
interfaces as you like and maintains one record per interface address. It runs
independently of the built-in DDNS service.

Current version: **1.1.9** &nbsp;•&nbsp; License: **Apache-2.0** &nbsp;•&nbsp;
[Changelog](CHANGELOG.md)

**Dashboard widget**

<img width="auto" height="150" alt="Dashboard widget" src="https://github.com/user-attachments/assets/a0319c3a-c4e3-4993-b52d-5fed52409e00" />

**Portal / status page**

<img width="900" height="auto" alt="Portal / status page" src="https://github.com/user-attachments/assets/a35b5097-5d4a-45aa-8806-7039e6c80eae" />

**Rule configuration**

<img width="900" height="auto" alt="Rule configuration" src="https://github.com/user-attachments/assets/fb6daf0a-a8ec-425e-8f6f-e0dead796236" />

---

## Contents

- [Features](#features)
- [Supported DNS providers](#supported-dns-providers)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Status colours](#status-colours)
- [Upgrading](#upgrading)
- [Debug information](#debug-information)
- [Reference](#reference)
- [License](#license)

---

## Features

- **Multi-WAN by design.** Each rule watches multiple WAN interfaces at once and maintains one A/AAAA record per interface address.
- **Dual stack.** Choose A, AAAA or both per rule. MWDDNS evaluates each WAN separately for IPv4 and IPv6.
- **Pluggable providers.** Cloudflare, Alibaba Cloud DNS (International and China), Alibaba Cloud ESA, PowerDNS.
- **Per-rule configuration.** Name, hostname, TTL, interfaces and record types, plus provider-specific fields.
- **Portal / status page** at *Services > Multi-WAN DDNS*, showing name, provider, hostname and per-interface IPv4/IPv6 with colour indicators.
- **Dashboard widget** ("Multi-WAN DDNS") with the same colour-coded status.
- **Force Update** button on every rule's edit page for an instant sync.
- **Background cron job** every 5 minutes, plus a gateway watcher that reacts to WAN address changes.
- **Proxy-aware status matching** for CDN/proxy modes, so proxied records are not reported as out of sync.
- **WebGUI upgrades** from an uploaded release ZIP or a verified GitHub release.
- **Privacy-preserving Debug reports** with structured, bounded diagnostics and no raw log export.
- Written in **PHP 8 + Python 3.11 + shell**.

Localized GUI strings are available in Simplified Chinese (`zh_CN`) and
Traditional Chinese (`zh_HK` / `zh_TW`).

---

## Supported DNS providers

| Provider key | Description | Authentication |
|---|---|---|
| `cloudflare` | Cloudflare (global) | Bearer API token |
| `alidns_intl` | Alibaba Cloud DNS, International (`ap-southeast-1`) | AccessKey + HMAC-SHA1 V1 |
| `alidns_cn` | Alibaba Cloud DNS, China mainland | AccessKey + HMAC-SHA1 V1 |
| `aliesa` | Alibaba Cloud ESA (Edge Security Acceleration) | AccessKey + ACS3-HMAC-SHA256 (OpenAPI V3) |
| `powerdns` | PowerDNS Authoritative Server (self-hosted) | `X-API-Key` header |

---

## Requirements

- **pfSense CE 2.8.0 or later.** 2.9.0 is verified on hardware; see [version support](#version-support).
- **Python 3.11**, installed as the pfSense `python311` package.
- **Credentials for at least one supported provider:**

| Provider | Needed |
|---|---|
| Cloudflare | API token + Zone ID |
| Alibaba Cloud DNS (intl / CN) | AccessKey ID + AccessKey Secret + root domain |
| Alibaba Cloud ESA | AccessKey ID + AccessKey Secret + Site ID |
| PowerDNS | API URL + API key + server ID + zone name |

### Version support

| pfSense CE | Status |
|---|---|
| **2.9.0** | **Verified on hardware.** Current baseline. |
| 2.8.x | Not device-tested. Takes the same code path as 2.9.0, so it is expected to work. |
| 2.7.x and earlier | **Not supported.** The installer refuses to run and changes nothing. |

For this plugin 2.9.0 is a removal, not an addition: it deleted the legacy
`parse_config()` configuration reader and added nothing MWDDNS needs. MWDDNS
uses `config_read_file()`, which has existed since 2.8.0, so 2.8.x and 2.9.x run
the same code path. Full analysis, including what to do with an existing 2.7.x
installation: [docs/pfsense-compatibility.md](docs/pfsense-compatibility.md).

---

## Installation

### 1. Install Python 3.11

> Skip this only if `/usr/local/bin/python3.11` already exists. A different
> Python version or a `python3` alias is not equivalent. Use the repository
> configured by pfSense; do not add a generic FreeBSD package repository.

```sh
pkg install python311
python3.11 --version   # verify
```

### 2. Install the plugin over SSH

Enable **System > Advanced > Secure Shell** first.

Connect from any terminal, replacing the address (and port, if customized):

```sh
ssh admin@192.168.0.1
ssh admin@192.168.0.1 -p 6666
```

The pfSense console menu appears after login:

```text
*** Welcome to pfSense 2.8.1-RELEASE on pfSense ***

 LAN (lan)    -> ix1  -> v4: 192.168.0.1/24
 Wan1 (wan)   -> igc0 -> v4/DHCP4: 192.168.0.2/24
 Wan2 (opt1)  -> igc1 -> v4/DHCP4: 192.168.0.3/21
 Wan3 (opt2)  -> igc2 -> v4/DHCP4: 192.168.0.4/25

 0) Logout / Disconnect SSH            9) pfTop
 1) Assign Interfaces                 10) Filter Logs
 2) Set interface(s) IP address       11) Restart GUI
 3) Reset admin account and password  12) PHP shell + pfSense tools
 4) Reset to factory defaults         13) Update from console
 5) Reboot system                     14) Disable Secure Shell (sshd)
 6) Halt system                       15) Restore recent configuration
 7) Ping host                         16) Restart PHP-FPM
 8) Shell
```

Choose **8) Shell**, then upload the release ZIP through the WebGUI first
(for example *Diagnostics > Command Prompt > Upload File*) and run:

```sh
unzip /tmp/pfSense-MWDDNS-(version).zip
cd pfSense-MWDDNS-(version)/
sh install.sh
```

Other installer options:

```sh
sh install.sh --help
sh install.sh --uninstall                # remove, keep config.xml settings
sh install.sh --uninstall --purge-config # remove and purge config.xml settings
```

### 3. Package Manager (future)

Once packaged as a proper FreeBSD `.pkg`, the plugin will be installable from
**System > Package Manager > Available Packages**.

---

## Usage

1. Go to **Services > Multi-WAN DDNS** and click **Add**.
2. Fill in the common fields:

| Field | Description |
|---|---|
| Rule Name | Friendly label shown in the portal |
| Hostname | FQDN to update, e.g. `home.example.com` |
| TTL | Seconds, 60-86400. 1 means automatic on Cloudflare and ESA; PowerDNS uses 300 instead. AliDNS minimum is 600 |
| Interfaces | Hold Ctrl/Cmd to select multiple WAN interfaces |
| Record Types | **A** (IPv4), **AAAA** (IPv6) or both. At least one is required. |

3. Select the **DNS Provider** and complete its fields (below).
4. Click **Save**. The cron job syncs records within 5 minutes.
5. To sync immediately, re-open the rule and click **Force Update**.

### Gateway status and DNS updates

| WAN status | What happens to its address |
|---|---|
| Online with an address | Publish the current address. |
| Unknown gateway with an address | Keep this WAN's last successfully synced address. If it was already removed, leave it out. |
| Configured family has no address | Keep the last synced address for 60 seconds from the first observation. Remove it if still missing at the next check at or after the deadline. |
| Down, disabled or explicit `no carrier` | Remove the address on this check. |
| Matching DHCPv4 lease has expired | Remove the IPv4 address on this check. IPv6 is evaluated separately. |

Confirmed loss takes priority over the grace period and gateway uncertainty.
MWDDNS checks the latest complete DHCPv4 lease for the same device and
address. A failed renewal alone does not establish expiry. Missing or
ambiguous lease data cannot trigger immediate removal. A shared address
stays published while another WAN still needs it.

For example, if WAN 1 has no monitoring report, WAN 2 changes IP and WAN 3
stays online, only WAN 2's address changes. The update message identifies
the uncertain WAN. Even if WAN 1 loses its IP, WAN 2 can change again
during those 60 seconds without restarting WAN 1's timer. An observed
address recovery cancels that timer. If every WAN is uncertain for a
record type, MWDDNS leaves that type untouched.

MWDDNS stores the history in `/var/run/mwddns/metadata.json` for each rule
definition. After a reboot, a rule edit or the first upgrade to this feature,
an unknown WAN may have no history. MWDDNS can still publish known addresses,
but it only removes old addresses it can attribute to a known WAN. Other
records may remain until monitoring recovers. DNS record order cannot tell
MWDDNS which WAN owns an address.

### Cloudflare

| Field | Description |
|---|---|
| API Token | Bearer token with *Zone > DNS > Edit* permission |
| Zone ID | 32-character hex value from Cloudflare Dashboard > Overview |
| Cloudflare Proxy | Enable or disable the orange-cloud CDN proxy |

### Alibaba Cloud DNS (International / China)

| Field | Description |
|---|---|
| AccessKey ID | RAM user AccessKey ID with `AliyunDNSFullAccess` |
| AccessKey Secret | The corresponding secret |
| Root Domain | Root domain registered in AliDNS, e.g. `example.com` |

> The subdomain prefix (RR) is derived automatically from hostname minus root
> domain. International uses endpoint `alidns.ap-southeast-1.aliyuncs.com`;
> China uses `alidns.aliyuncs.com`.

### Alibaba Cloud ESA

| Field | Description |
|---|---|
| AccessKey ID | RAM user AccessKey ID allowed `esa:GetSite`, `esa:ListRecords`, `esa:CreateRecord`, `esa:UpdateRecord` and `esa:DeleteRecord` |
| AccessKey Secret | The corresponding secret |
| ESA Site ID | Numeric site ID from ESA Console > Sites |
| ESA API endpoint | `esa.cn-hangzhou.aliyuncs.com` (default) or `esa.ap-southeast-1.aliyuncs.com`. If one cannot find the site, try the other. |
| ESA proxy acceleration | Serve the hostname through ESA. Required for sites using CNAME access. MWDDNS applies it on every create and update |
| ESA business type | `web`, `api` or `image_video`, used when proxy acceleration is on |

> ESA stores IPv4 and IPv6 together in one `A/AAAA` record, which must contain
> at least one IPv4 address. MWDDNS therefore keeps a single `A/AAAA` record
> per hostname, and cannot publish IPv6 addresses while no IPv4 address is
> available. A hostname equal to the site name is written as `@`.
>
> A rule saved before the proxy settings existed keeps the record's console
> settings on update. MWDDNS also refuses to delete such a record when
> re-creating it would lose its proxy acceleration or business type. Save the
> rule once to choose these settings explicitly.

### PowerDNS

| Field | Description |
|---|---|
| API Server URL | Base URL of the PowerDNS HTTP API, e.g. `http://pdns.lan:8081` |
| API Key | Value of `api-key=` in `pdns.conf` |
| Server ID | PowerDNS server identifier, almost always `localhost` |
| Zone Name | Authoritative zone containing the hostname, e.g. `example.com` |
| Read the whole zone | Off by default. Recommended for PowerDNS 4.9 and earlier when filtered reads omit disabled records. See below. |

MWDDNS checks each configured A or AAAA record set before writing. When the addresses and TTL match and no disabled records are visible, it skips the PATCH for that set. This avoids unnecessary SOA serial changes on zones with `SOA-EDIT-API`.

On PowerDNS 4.9 and earlier, queries by hostname and record type can omit disabled records. For example, the default gmysql, gpgsql and gsqlite3 queries do this in PowerDNS 4.8 and 4.9. MWDDNS can then leave disabled records in storage even when the desired record set is empty. PowerDNS 5.0 and later include disabled records by default, so you can usually leave this option off.

If filtered reads omit disabled records you want to remove, enable **Read the whole zone**. MWDDNS reads the zone once per rule to check both A and AAAA records. This can transfer much more data for large zones.

Cron and gateway-triggered updates share **10 seconds of PowerDNS read time per run** across all rules. Each GET response is limited to **4 MiB**, including filtered reads. If a read fails, exceeds either limit or has less than a second available, MWDDNS sends the usual PATCH for sets with a complete list of desired addresses. This can raise the SOA serial even when the addresses are unchanged.

When an unknown WAN has no history, MWDDNS needs a successful read to retain
unassigned addresses during replacement. If that read fails, it skips the
affected record type and reports an error.

---

## Status colours

Used on both the portal page and the dashboard widget.

| Colour | Meaning |
|---|---|
| Green | The DNS lookup for the hostname already contains this interface IP |
| Red | The interface IP is **not** yet in DNS: update pending or failed |

**Proxy-mode matching.** When a provider configuration intentionally hides
origin IPs behind a proxy or CDN, such as Cloudflare orange-cloud mode or ESA
proxy acceleration, recursive DNS answers return edge proxy IPs rather than
your origin A/AAAA values. In those modes MWDDNS matches status against the
provider's API record list, when available, to avoid false "out of sync"
indicators.

---

## Upgrading

Upgrades preserve existing rules, credentials and Debug preferences. **Do not
uninstall first.**

- **Over SSH:** repeat the `sh install.sh` flow with the newer release.
- **From the WebGUI** (1.0.10 and later): open **Services > Multi-WAN DDNS > Plugin upgrade**.

The upgrade page accepts a release in two ways:

1. **Upload a release ZIP,** wait for validation, choose a mode, then click **Upgrade now**.
2. **Check GitHub** for the latest stable release and download its exact versioned ZIP. Checking and downloading never install automatically, and no scheduled check or background auto-update exists. Requests use verified HTTPS with a fixed repository, redirect-host restrictions, no credentials or proxies, size and time limits, and a SHA256 that must match GitHub's asset digest.

Only numeric `major.minor.patch` release ZIPs with a release manifest are
accepted, not GitHub source-code archives. Equal or older versions are rejected
and there is no bypass switch. The ZIP limit is 8 MiB, and the WebGUI/PHP upload
limit may be lower.

### Data modes

**Preserve data** is the default. **Reset data** requires typing `CLEAR MWDDNS`
and removes only MWDDNS rules, provider credentials, preferences, cache/status
and Debug data, after a backup. Other pfSense settings and existing records at
the DNS provider are not deliberately cleared.

### Backups and temporary files

Before either mode, private backups of plugin configuration, existing
application files and runtime data are written under
`/conf/mwddns-backups/upgrade-ID` (directories `0700`, files `0600`).

> These backups contain credentials and survive reset and reboot. **Do not share
> them.** They are never deleted automatically; remove old backups only after
> acceptance and your own retention decision.

Uploads, extracted files and status live under `/tmp/mwddns-upgrade` and are
lost on reboot. At most three temporary uploads are kept; use **Discard
temporary upload** to free a slot without deleting its backup.

### Access control

The page requires UID-0 administrator or effective `page-all` privilege without
read-only restrictions. A delegated MWDDNS page privilege alone is insufficient.
pfSense authentication, CSRF protection and the plugin form token remain
enabled.

### Trust and failure handling

> **Only install trusted releases.** The installed worker validates archive
> paths, file types, counts and sizes, the manifest SHA256 and matching version
> fields before executing the ZIP's installer as root. The manifest is integrity
> metadata, **not a digital signature or proof of publisher identity**. Confirm
> the source and compare the displayed archive SHA256 against an independently
> trusted checksum.

Installation runs in a background process, serializes MWDDNS operations and
verifies the installed files, version and watcher. It does not restart PHP-FPM
or nginx. Failure triggers a best-effort rollback of backed-up MWDDNS files and
configuration; unrelated effects of an arbitrary trusted installer cannot be
rolled back.

Do not reboot or make concurrent pfSense configuration changes during
installation: the official configuration writer serializes file replacement, not
the entire read-modify-write transaction across all system writers. Power loss
or a reboot can interrupt installation before rollback and require manual
recovery from the persistent backup and a known-good release. Offline fixtures
are not a device upgrade or power-loss-recovery certification.

---

## Debug information

**Services > Multi-WAN DDNS > Debug information** collects bounded, structured
diagnostics from logs that already exist on the firewall. Choose a window
(default 3 days, range 1-14) and the sources to include, then click **Save and
collect**. It reads existing logs only: it does not record future activity,
change DNS, restart services or upload anything.

Exports are structured diagnostics, not raw messages with a best-effort scrub.
Only fixed event categories, validated dates and numbers, known program and
function names, and opaque aliases (`WAN_1`, `IP4_2`, …) leave the collector.
Arbitrary text, usernames, domain names, credentials and configuration are never
exported, and there is no raw download switch. The private interface-name legend
appears only on the authenticated page; do not share screenshots of it.

Reports are root-private runtime files under `/tmp/mwddns-debug`. They expire
for download after 24 hours, at most three jobs are retained, and preview is
limited to 128 KiB. Use **Download sanitized report** for the full JSON.

Collection is bounded by wall-clock, CPU, memory, scan-byte and output limits,
so a long window may be partial. Check `partial`, source warnings, dropped
counts and coverage timestamps before drawing conclusions.

> Full reference, including the privacy model, resource limits, event allocation
> and the `mwddns-debug-v2` schema: **[docs/debug-information.md](docs/debug-information.md)**.

---

## Reference

### Configuration storage

Rules live in pfSense's `/cf/conf/config.xml` under the `<mwddns>` element. The
`provider` field selects the module that handles the sync. The `record_types`
field is space-separated (`A`, `AAAA` or `A AAAA`). Existing rules without those
fields default to `cloudflare` and `A` respectively.

```xml
<mwddns>
  <!-- Cloudflare dual-stack example -->
  <rule>
    <provider>cloudflare</provider>
    <name>Home WAN - CF</name>
    <token><!-- Cloudflare API token --></token>
    <zone_id>0123456789abcdef0123456789abcdef</zone_id>
    <hostname>home.example.com</hostname>
    <ttl>300</ttl>
    <proxied>0</proxied>
    <record_types>A AAAA</record_types>
    <interfaces>wan opt1</interfaces>
  </rule>
  <!-- PowerDNS IPv6-only example -->
  <rule>
    <provider>powerdns</provider>
    <name>Home WAN - PDNS IPv6</name>
    <pdns_url>http://pdns.lan:8081</pdns_url>
    <pdns_api_key><!-- API key --></pdns_api_key>
    <pdns_server_id>localhost</pdns_server_id>
    <pdns_zone>example.com</pdns_zone>
    <hostname>home.example.com</hostname>
    <ttl>300</ttl>
    <record_types>AAAA</record_types>
    <interfaces>wan</interfaces>
  </rule>
</mwddns>
```

### Sync algorithm

1. Evaluate [gateway status](#gateway-status-and-dns-updates), link state and address availability separately for each WAN and record type. Track missing addresses per rule, WAN and family in runtime metadata.
2. Combine current and retained addresses. Two WANs can share one DNS address while keeping separate histories.
3. Sync each record type through the provider. Limit deletions when ownership is uncertain.
4. Save only provider-confirmed changes. A failed AAAA update does not discard a successful A update. For Cloudflare and AliDNS, individual writes can succeed even when another address of the same type fails.

### Source tree

```text
src/usr/local/
├── pkg/
│   ├── mwddns.inc                    # Core library: config, interface IPs, DNS status, provider dispatch, cron
│   ├── mwddns.xml                    # pfSense package definition: menu, privileges, installed files
│   └── mwddns/
│       ├── cloudflare.php            # Cloudflare provider
│       ├── alidns.php                # Alibaba Cloud DNS (intl + CN)
│       ├── aliesa.php                # Alibaba Cloud ESA
│       ├── powerdns.php              # PowerDNS HTTP API
│       ├── debug.inc                 # Debug job settings, storage and retention
│       ├── upgrade.inc               # Upgrade job state, privilege checks, upload limits
│       └── locale/
│           ├── zh_CN.php             # Simplified Chinese
│           └── zh_HK.php             # Traditional Chinese (HK terminology)
├── www/
│   ├── mwddns.php                    # Rules list / portal status page
│   ├── mwddns_edit.php               # Add / edit rule, incl. Force Update
│   ├── mwddns_debug.php              # Debug information page
│   ├── mwddns_upgrade.php            # Plugin upgrade page
│   └── widgets/widgets/
│       └── mwddns.widget.php         # Dashboard widget
├── bin/
│   ├── mwddns_cron.php               # Periodic cron runner (every 5 minutes)
│   ├── mwddns_gateway_watcher.py     # Gateway / WAN address change watcher
│   ├── mwddns_debug.py               # Bounded, privacy-preserving diagnostics collector
│   ├── mwddns_debug_snapshot.php     # Private collector context, anonymous pipe only
│   ├── mwddns_upgrade.py             # Upgrade worker: validation, install, rollback
│   └── mwddns_upgrade_config.php     # MWDDNS config subtree backup / restore helper
└── etc/rc.d/
    └── mwddns_watcher                # rc script for the gateway watcher daemon

install.sh                            # Manual install / uninstall helper
```

### Adding a new DNS provider

1. Create `src/usr/local/pkg/mwddns/<key>.php`.
2. Implement the three contract functions:
   - `mwddns_{key}_fields(): array` — field definitions for the edit UI.
   - `mwddns_{key}_validate(array $post, array &$errors): bool` — validate provider-specific POST fields.
   - `mwddns_{key}_update(array $ipsByType, array $rule, array $removeOnly = [], array $held = []): array` — sync records and return `ok`, `message` and `actions`. On partial success, return `synced_types` listing only fully synced types.
3. Register the provider in `mwddns_get_providers()` inside `mwddns.inc`.
4. Add the new file to `install.sh`, `mwddns.xml`, and the reviewed-source allowlist in `.gitignore`.

`$ipsByType` has the shape `['A' => ['1.2.3.4' => true, …], 'AAAA' => ['::1' => true, …]]`.
Leave omitted types untouched. An empty address set requests removal of stale
records, subject to the same deletion limits as a nonempty set.

- `$held` lists retained addresses already included in `$ipsByType`.
- Report confirmed individual writes in `actions` with their type, address,
  operation and success flag. Use `cleared_types` for a family that the
  provider removed when it could not publish the requested addresses.
- If `isset($removeOnly[$type])`, delete **only** addresses in that set.
  An empty set forbids all deletions for the type. Providers replacing an
  entire record set must merge existing addresses first or skip that type
  if the read fails.

---

## Watcher health and service control

The rules page, dashboard widget and Debug snapshot report watcher health
separately from the last successful rule update. Viewing status never
starts a service or changes DNS.

The watcher normally polls every five seconds for gateway changes, selected
WAN address and link changes, and pending deadlines. When only a grace
period or lease expires, it rechecks just the due rules. Each check reads
the current state again, so a renewed lease can move the deadline.
The five-minute cron job remains the fallback when the watcher is stopped.

The grace period stores a deadline and releases the update lock between
runs. Normal updates, including Force Update, can run during that minute.
The updater calls DNS providers synchronously. A slow request can delay
the next poll. If another operation holds the lock, the watcher retries
the missed change after 30 seconds. New changes can trigger an earlier run.

The rules page and dashboard stay quiet while the watcher is healthy or updating
DNS normally. Attention states still show a banner, including stopped, recovering,
stale, unavailable heartbeat, missing supervision, maintenance and unknown status.
Debug snapshots retain the full health state, including healthy operation.

Installation creates `/usr/local/etc/rc.d/mwddns_watcher.sh` for pfSense package
startup. A volatile once-per-boot latch avoids restarting a manually stopped
watcher when pfSense reloads packages after interface events. FreeBSD `daemon`
restarts an unexpectedly exited worker after 10 seconds. It does not restart an
intentionally stopped supervisor or automatically kill a hung worker.

```sh
/usr/local/etc/rc.d/mwddns_watcher onestatus
/usr/local/etc/rc.d/mwddns_watcher onestop
/usr/local/etc/rc.d/mwddns_watcher onestart
```

Manual stop lasts until explicit start or the next reboot. To also disable boot
startup, set `mwddns_watcher_enable=NO` using `sysrc`, then stop the service.
Uninstall disables boot startup and stops the supervisor before deleting files.
Upgrades initiated by 1.1.4 or later defer startup until validation finishes and
preserve a previously stopped service. Upgrading from 1.1.3 retains that older
upgrader's existing start-after-install behavior.

## License

Licensed under the **Apache License 2.0**. See [LICENSE](LICENSE).

The gateway watcher module (`mwddns_gateway_watcher.py`) is adapted from
[psych0d0g/pfSense-MWAN-DDNS](https://github.com/psych0d0g/pfSense-MWAN-DDNS)
(Apache License 2.0). See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for
complete third-party attribution.
