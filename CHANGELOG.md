# Changelog

Release notes and maintenance history for pfSense-MWDDNS.
See [README.md](README.md) for installation, usage and current operational guidance.

## 1.1.9 release

- Keep the last successfully synced address when gateway monitoring is unknown and the WAN still has an address. Other WANs in the same rule can keep updating.
- Give a missing address 60 seconds to recover, separately for each rule, WAN and record type. Confirmed loss of carrier, an expired matching DHCPv4 lease or a down or disabled WAN bypasses the grace period.
- Watch selected WAN address and link changes. Recheck due rules without holding the update lock during the grace period, and retry changes missed while the lock was busy.
- Protect unassigned DNS addresses when WAN history is unavailable. Resume normal cleanup once the WAN status is known.

## 1.1.8 release

- Skip PowerDNS writes when the requested A or AAAA records and TTL already match. This reduces unnecessary SOA serial changes. Thanks to @psych0d0g for the provider update in #12.
- Allow one whole-zone read per rule when filters omit disabled records. Keep this option off by default.
- Share 10 seconds of optional PowerDNS reads across each cron or gateway-triggered run. Limit each GET to 4 MiB and release the previous filtered result before reading the next record type.
- Use only complete HTTP 200 lookup results for comparison. When a lookup fails, returns partial content or exceeds a limit, write the unchecked record sets as before.

## 1.1.7 release

- Hide routine healthy/updating Watcher banners on the rules page and dashboard widget. Keep all attention-state warnings and the full Debug health snapshot.
- Clear the initial focus that pfSense assigns to the first rule's delete button when opening the rules page. Keep keyboard focus indicators, native button semantics, localized confirmation, POST, CSRF and revision checks.
- Add local regression coverage for healthy/abnormal banner rendering and one-time focus cleanup, including subsequent keyboard navigation and confirmation cancellation.
- No changes to DNS synchronization, rule data, service startup/recovery, cron, upgrade preservation or rollback behavior.

## 1.1.6 release

- Fix Watcher health falsely reporting a running supervisor and worker as stopped on FreeBSD. Each headerless `ps` column now has a separate `-o` argument; FreeBSD treats text after `=` within one argument as the column header.
- Report unparseable process output or an unexpectedly empty successful query as unknown rather than not running. Retain process identity, parent/child, zombie and heartbeat checks.
- Audit the other `ps` call in the Debug collector: its comma-separated columns have no header overrides and remain valid without changes. Rules page, dashboard and Debug health continue to share the same corrected helper.
- Add regression fixtures modelling the official FreeBSD `ps` format parser, including the original one-column failure, malformed output and service/heartbeat states. Re-run retained-data/rollback upgrades from 1.1.3, 1.1.4 and 1.1.5. Platform fixtures do not replace native pfSense/FreeBSD acceptance testing.
- No changes to provider synchronization, rule storage, cron, Watcher startup/recovery, manual-stop protection, installation or rollback behavior.

## 1.1.5 release

- Fix upgrades from 1.1.3 aborting before file installation: the old upgrade worker already stops Watcher, while the legacy service script returns failure if stopped a second time. The installer now checks status and skips only an already-stopped service; unknown status and genuine stop failures still abort before copying files.
- Retain the 1.1.4 Watcher boot, recovery and health improvements, native control styling, provider behavior, configuration backups and transactional rollback.
- Add offline regressions using the original 1.1.3 upgrade worker and legacy service script with the installer's actual pre-copy shell logic. Cover initially running/stopped services, retained configuration/runtime/Debug data, reset backups and injected installation/hash failures. The unchanged 1.1.4 ZIP is a negative control for the double-stop regression.
- Validation uses isolated platform fixtures, not native pfSense/FreeBSD certification. Upgrades initiated by 1.1.3 retain its original start-after-install behavior; 1.1.4+ upgrade workers preserve a previously stopped service.

## 1.1.4 release

- Install a pfSense-compatible `.sh` boot bridge without changing legacy ZIP
  admission rules. Keep the explicit Python 3.11 interpreter and detached syslog
  output so starting the watcher does not hold a WebGUI/installer pipe open.
- Supervise the watcher with FreeBSD `daemon -R 10`. Stop the supervisor before
  its worker; manual stop, upgrades and uninstall do not trigger a respawn.
- Stop the old worker before replacing files. Transactional upgrades defer the
  watcher start until verification/reset completes and preserve a stopped service.
- Show separate watcher process/heartbeat health on the rules page, dashboard
  widget and privacy-filtered Debug snapshot. A successful DNS update is not
  evidence that the watcher is currently running.
- Restore native pfSense control styling instead of forcing every button, input,
  badge, alert and code block to have square corners. Keep existing page spacing.
- Offline regression tests do not substitute for an on-device reboot/failover test.

## 1.1.3 release

- Require pfSense CE 2.8.0 or later; 2.7.x is no longer supported. 2.9.0
  remains the platform baseline verified on hardware with earlier releases,
  and 2.8.x support rests on source-level analysis.
- Remove the `parse_config()` fallback. `install.sh` checks for
  `config_read_file()` before copying or removing plugin files. It also rejects
  a configuration load that ends before the success marker is printed,
  including early exits with status 0.
- Rewrite the Alibaba Cloud ESA provider for the ESA 2024-09-10 RPC API and the
  OpenAPI V3 (ACS3-HMAC-SHA256) signature; earlier requests could not succeed.
  Keep one A/AAAA record per hostname holding every address, as ESA requires,
  with at least one IPv4 address. Write the site apex as `@`.
- Add ESA rule settings for the API endpoint (Hangzhou or Singapore), proxy
  acceleration and business type. Apply the proxy settings on every create and
  update. Refuse DNS-only records on sites using CNAME access. Rules saved
  before these settings keep the ESA console settings, and a deletion that
  could not later be restored is refused until the rule is saved. The RAM
  policy needs `esa:GetSite` and the four record actions.
- Check ESA status through the API for proxied rules and for rules saved before
  the proxy setting existed, so origin addresses are not compared with ESA edge
  addresses.
- Read every AliDNS and Cloudflare listing page before syncing each address
  family, so stale records beyond the first page are deleted. An incomplete
  listing skips changes for that family; other families may still be updated.
- Update Cloudflare records with PATCH, preserving their comments, tags and
  settings, and compare IPv6 addresses in canonical form.
- PowerDNS has no automatic TTL, so TTL 1 now publishes 300 seconds instead of
  one second.
- Reorganise the README and move the Debug and pfSense compatibility references
  to `docs/`.
- Existing 1.1.1 and 1.1.2 installations on pfSense 2.8.0 or later can upgrade
  with Preserve data: through the GitHub check/download once the 1.1.3 release
  ZIP is published, or by manual ZIP upload. Upgrade pfSense 2.7.x to 2.8.0 or
  later first. After upgrading, open and save each ESA rule to choose its proxy
  settings explicitly.
- The 1.1.3 changes were checked offline against stubbed pfSense functions and
  mock provider APIs. They have not yet been tested on a real firewall or
  against live provider accounts.

## 1.1.2 release

- Store new Debug reports in private `/tmp/mwddns-debug` instead of the small
  pfSense `/var/run` filesystem. Keep legacy reports downloadable/deletable,
  the three-job/24-hour bounds and boot-time removal of temporary reports.
- Check report storage capacity before collection and before writing, retaining
  a 1 MiB safety margin. Clean failed temporary output before recording failure;
  reserve a small status-write allocation and distinguish space/quota failures.
- Record encoding, space-check, write, flush, publication and final-status stages,
  bounded byte counters and numeric I/O errors without private paths or messages.
- Include the new Debug store in upgrade locking, backup-before-reset and rollback.
  Preserve rules, credentials, DNS-provider features and the existing ZIP upgrade
  format. Existing 1.1.1 installations can use GitHub check/download then confirm
  a preserve-data upgrade; manual ZIP upload remains supported.

## 1.1.1 release

- The upgrade page can check GitHub's latest stable release, download its exact
  versioned upgrade ZIP, and pass it through the existing confirmation/install
  flow. Checking and downloading never install automatically. No cron check
  or background auto-update has been added.
- GitHub requests run in a bounded worker with verified HTTPS, fixed repository
  and redirect-host restrictions, no credentials/proxies, size/time limits and
  pinned release/asset identity. The downloaded SHA256 must match GitHub's
  asset digest; all existing manifest, file and newer-version checks still apply.
  These integrity checks are not a digital publisher signature.
- Three retained jobs and one provisional check/upload are permitted. Previous
  jobs are pruned only after a newer ZIP passes validation. If a provisional
  check/download fails, discard that job before retrying when all slots are full.
  Active/interrupted/recovery-required jobs and persistent backups are protected.
- PHP-FPM opcode invalidation is recorded once per completed upgrade rather than
  repeated on every status/history read.
- First install 1.1.1 using the existing manual upload/install route. Its new
  online flow can install subsequent newer releases; equal/older versions remain
  rejected. Network failure leaves manual upload available.

## 1.1.0 release

- Show actual collection-wide Debug totals after completion instead of reset
  source counters. Keep per-source checkpoints for active and failed jobs.
- Preserve bounded, structured diagnostic exports and all existing resource
  limits. Missing or rotated-away logs remain explicit coverage limitations.
- Keep one shared collector version declaration for compatibility with existing
  GUI upgrade validators; installer, package XML and collector versions agree.
- Include the preceding maintenance updates: rule copying and duplicate-name
  protection, native action icons and Cloudflare proxy indicators, consistent
  rectangular/localized pages, Debug history and failure diagnostics, and
  bounded upgrade-upload retention.
- Upgrade using the attached versioned release ZIP with Preserve data selected.
  GitHub's automatic source archives are not GUI upgrade packages.

## 1.0.18 maintenance update

- Prevent collector deadlines from being swallowed as recoverable log I/O errors.
- Retain bounded, privacy-safe progress and failure codes with elapsed/CPU timings.
- Add failure diagnostic downloads and live progress to the existing Debug page.
- Distinguish an explicitly recorded failure from an unconfirmed stale status;
  keep worker locks to protect active jobs during removal and new collection.
- Preserve existing collection limits, DNS behavior and saved configuration.

## 1.0.17 maintenance update

- Add a native `fa-regular fa-clone` action before Edit. It opens the Add Rule
  form with the source configuration, including provider fields and credentials,
  prefilled. Source revision checks prevent a stale list from copying a
  different rule after reindexing. No rule is saved and no DNS update starts
  until Save; Cancel or leaving abandons the copy. Runtime update metadata is
  not copied, and credentials are not put in URLs or draft storage.
- Keep the source name in the form and require a different name before saving.
  Names are compared after trimming surrounding whitespace and folding ASCII
  letter case. New rules and edits reject conflicts with a translated error;
  an edit excludes its own name. The shared write lock rejects any increase in
  duplicate-name counts without preventing removal of legacy duplicates.
- Save retains the existing CSRF/revision checks and immediate DNS update
  behavior. A rejected save does not invoke the updater.

## 1.0.16 maintenance update

- Align the edit and delete controls in a shared flex row with matching 18px
  native icons and equal-height transparent controls. Existing delete
  confirmation, POST, revision and CSRF checks are unchanged.
- Start the Cloudflare token storage warning on a separate line, retaining
  its translated text and warning emphasis.
- The version increment allows testing the normal data-preserving upgrade
  from 1.0.15. DNS update behavior and upload/report retention are unchanged.

## 1.0.15 maintenance update

Rule deletion uses the native Font Awesome `fa-solid fa-trash-can` icon without
a filled button background. The red icon keeps the existing confirmation,
POST, revision check and CSRF protection.

Uploading a fourth release automatically removes the oldest idle temporary
upload to maintain the three-job limit. Ready, expired, completed, failed and
rolled-back jobs are eligible only when their worker lock is free and their
persisted state is idle. Active, interrupted, unknown and recovery-required
jobs are not automatically removed. If all slots are protected, the upload is
refused with an explanation. Temporary cleanup is bounded to the selected
private `/tmp/mwddns-upgrade/job-*` tree and does not follow symbolic links.
Persistent credential-bearing backups in `/conf/mwddns-backups` are never
removed by upload rotation.

Debug history lists report times, statuses and open/download actions.
The existing 24-hour expiry and three-job retention policy are unchanged.

## 1.0.14 maintenance update

- Add bounded, structured WebGUI diagnostics without exporting requests, endpoints
  or raw messages. Existing privacy filters, WAN/PID identity and quotas remain.
- Keep Debug table identifiers/timestamps/numeric groups intact and format visible
  coverage timestamps with the browser locale/time zone; JSON remains ISO.
- Use a red delete-rule button with a separate trash icon, preserving POST/CSRF,
  revision checking and explicit confirmation.
- Use a localized upgrade confirmation dialog and translated validation/stage
  labels. The exact reset phrase remains CLEAR MWDDNS; server-side trust, CSRF,
  version, backup and reset checks are unchanged.
- Share square-corner styling across the rule, edit, Debug and upgrade pages.
  Upgrades still preserve data by default.

## 1.0.13 maintenance update

- Let busy Debug sources borrow unused scan time and candidate capacity while
  preserving reservations for unvisited sources and all existing process limits.
- Keep the 5,000-group final output and 6 MiB report caps; do not merge DHCP WAN
  or PID identities. Existing five-minute request histograms remain available.
- Explain limit reasons and per-stage dropped counts in English, Traditional
  Chinese and Simplified Chinese, with actual scan time and requested-window bounds.
- Upgrade using the existing WebGUI ZIP upload with data preservation selected,
  or the original installer without uninstalling. Rules and credentials remain
  unchanged. A 14-day request is still not a guarantee of 14-day retained logs.

## 1.0.12 maintenance update

- Show **Discard temporary upload (keep backup)** for jobs whose status file is
  missing or malformed. The action still requires an authenticated administrator,
  a valid POST/CSRF token and the existing worker lock/path checks.
- Checking, queued and running jobs remain protected. Cleanup affects temporary
  upload files only, never the persistent upgrade backup.
- Existing 1.0.10/1.0.11 installations can upload the versioned 1.0.12 release ZIP.
  If an older installation already has all three slots blocked by unreadable
  jobs, use the original manual installation flow without uninstalling; the
  newer cleanup page is available only after that installation completes.

## 1.0.11 maintenance update

- Treat both `false` and `-1` configuration-write results as failures during
  rule/Debug saves and installer registration/removal.
- Clean incomplete uploads before starting a worker. Discarding an abandoned
  upload no longer requires a readable status file; worker locking, temporary
  path restrictions and persistent backups are unchanged.
- An existing 1.0.10 installation can upload the versioned 1.0.11 release ZIP
  through the upgrade page. Keep **Preserve data** selected for a normal update.

## 1.0.6 candidate follow-up

* Provider add/update failure preserves old records for the affected family;
  a successful family still reconciles normally and a confirmed-empty family
  still clears its records.
* Failed configuration writes are shown in the GUI, retain submitted inputs,
  and do not start a DNS update. Full backup data and inactive credentials remain.
* List/widget GET requests only read locally cached observations. Missing,
  failed or older-than-six-minute observations display as unknown, not red.
  CLI updates refresh actual provider/DNS observations; fresh installs can show
  pending status until the next five-minute cron run.
* Manual updates keep their immediate behavior but share a 20-second HTTP
  budget and release the browser session lock before external work. CLI rules
  use a 90-second HTTP budget. This bounds HTTP operations, not OS DNS resolver
  delays; resolver work is kept out of GUI requests.
* PHP 8.5's deprecated `curl_close()` calls were replaced with object release.
* ESA's API path is initialized in the scope used by the provider dispatcher.

On-device acceptance is still required; offline success alone is not a
production compatibility guarantee.

## Compatibility and safety repair (2026-09-08)

The compatibility changes below preserve existing features while making
configuration access and monitoring failures explicit.

* Configuration: prefer `config_read_file(false, false)`; its return value is
  boolean, not a configuration array. Use `parse_config(true)` only on older
  systems which lack the newer function. Stop on an unreadable configuration.
* Monitoring: PHP and Python connect to dpinger Unix stream sockets with
  bounded reads. Unreadable, missing or malformed monitoring is **unknown**,
  not **down**. Affected A or AAAA RRsets are preserved; a confirmed all-down
  family can still be cleared. Administratively disabled gateways/interfaces
  and explicitly unmonitored gateways are handled separately.
* Family selection: use the matching IPv4 or IPv6 gateway, including dynamically
  generated gateway definitions. Ambiguous gateway mappings are not guessed.
* Concurrency: saves, deletions and DNS updates share one operation lock. Forms
  carry a configuration revision and stale edits are rejected. Updates recheck
  their rule after reloading configuration. Competing requests ask for a retry.
* Runtime timestamps/status live in `/var/run/mwddns/metadata.json`, not in
  `config.xml`. Metadata writes use a lock and atomic replacement; entries are keyed by rule
  fingerprints so deletion/reordering cannot attach a result to a different rule.
* PowerDNS: choose **HTTP** or **HTTPS** with the connection-protocol selector.
  Existing rules derive their selection from the saved URL. The hostname, port,
  path and credentials are preserved. HTTP shows a clear unencrypted-transport
  warning; HTTPS verifies the certificate and hostname. No separate HTTP
  permission checkbox or automatic switch to HTTPS is required.
* Full backups: all provider credentials remain in pfSense configuration,
  including inactive-provider fields. Protect backups as secrets; this repair
  does not remove credentials or introduce machine-bound encryption.
* Installation and removal no longer suppress PHP failures or report success
  after a failed configuration write. An interrupted operation may require
  rerunning the installer after resolving the reported error.

Validate compatibility in an isolated pfSense VM with test DNS zones before
production rollout. Offline checks do not certify device behavior or establish
the cause of nginx/PHP-FPM HTTP 50x errors.
