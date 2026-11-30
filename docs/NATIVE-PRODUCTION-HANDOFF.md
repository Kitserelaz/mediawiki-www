# Native production migration handoff

**Status: cutover complete — production runs natively on systemd.** Docker is retained, stopped, as the seven-day recovery state.

This document previously described a paused migration. The staging refresh, final transfer and cutover were executed after that handoff and finished successfully. Everything below reflects the state verified on **2026-11-26** (UTC). Treat any older snapshot as historical.

## Verified current state (2026-11-26)

Read-only checks, all passing:

| Check | Result |
| --- | --- |
| Native markers | `/etc/cloudwiki/runtime.json`, `native-migration/writes-started.json`, `native-migration/completed.json`, and `accepted-native-config.json` all exist |
| Deployment progress | `/var/lib/cloudwiki/deployment-progress.json` → `status: success`, `stage: complete`, commit `033bc8df9b44455aaa83da3d38b8dba2db71ba31` |
| HAProxy backends | `server caddy 127.0.0.1:18443 send-proxy-v2` (TLS) and `server caddy 127.0.0.1:18088` (HTTP) — native listener |
| Docker | 0 containers running; all retained containers `Exited` |
| Native units | mariadb, redis, memcached, php, worker, provisioner, jobchron, scheduler, creation-events, counter, caddy, cloudflared, editor, grafana, prometheus, node-exporter, blackbox-exporter — all active |
| Health payload | `/var/lib/cloudwiki-native/health.json` reports `healthy` for every application service, collected every 60 s by `cloudwiki-native-health.timer` |
| Live writes | native `metawiki.revision` advancing (latest timestamp minutes old) — production is actively writing natively, not serving a stale copy |
| Public HTTP | `meta`, `southpark`, `worldpedia`, `login` `api.php` siteinfo → 200; `admin` → 303, `grafana` → 307 (auth redirects) |
| Port 3306 | `cloudwiki-mysql-public.service` (socat) → native MariaDB `127.0.0.1:3307`; the old host `mariadb.service` is inactive |
| Failed units | `cloudwiki-wildcard-renew.service` only (see open issues) |

`www.cloudwiki.us` returns 404 "Wiki not found". That is correct behaviour for a domain that is not a configured wiki; it is not an outage. The wikis themselves return 200.

`/srv/cloudwiki/current` → `/var/www`. This is a **deliberate-looking deviation** from the documented release layout and must not be "corrected" blindly (see below).

## SSH access and workspaces

```sh
ssh -o BatchMode=yes ubuntu@15.204.121.114
```

- Server hostname `vps-1c6fc5e1`, Ubuntu 26.04.1 LTS, user `ubuntu`, passwordless `sudo`.
- Private key `/Users/mizu/.ssh/id_ed25519` (default identity works; use `-i` only if needed). Do not disable host-key verification or print key material.
- Server has been up continuously since 2026-11-23 00:36 UTC; no reboot occurred during or after cutover.

| Repository | Local workspace | Production checkout |
| --- | --- | --- |
| `Kitserelaz/mediawiki-www` | `/Volumes/1TB SSD mew/www` | `/var/www` |
| `Kitserelaz/wiki-admin-panel` | `/Volumes/1TB SSD mew/wiki-admin-panel` | `/opt/wiki-admin-panel` |

Run production Git as root with an explicit ownership exception:

```sh
sudo git -c safe.directory=/var/www -C /var/www status --short
sudo git -c safe.directory=/opt/wiki-admin-panel -C /opt/wiki-admin-panel status --short
```

## Open issues

### 1. `/srv/cloudwiki/current` points at `/var/www`

Caddy serves `root * /srv/cloudwiki/current/mediawiki`, so production currently executes **the mutable operator checkout** at `/var/www`, not an immutable release.

- `/var/www` is at `6d4a736b8`; local `main` is one commit ahead at `650f17648`.
- The prepared release `/srv/cloudwiki/releases/033bc8df9…` exists but is **unused and older** than the running checkout.
- `docs/NATIVE-PRODUCTION.md` states the opposite invariant ("editing source does not change the active release"), and `deploy/native/control.py` symlinks `current` to a release.

Consequences: browser-editor edits under `/var/www` go live immediately with no deploy, and the next panel Deploy will rewrite `current` to a release path, silently changing what is served.

**Do not repoint `current` to `033bc8d`.** That release predates the running checkout and would downgrade code. The correct fix is to re-stage at the intended commit (panel Deploy, or the native staging path) and then let it set `current` to that fresh release — after confirming which commit should be live.

### 2. `cloudwiki-wildcard-renew.service` fails

```
mktemp: Read-only file system (os error 30) at path "/etc/haproxy/certs/.admin.dWjco8"
```

The November 23 journal records the failure in the Docker-era unit's control process. The archived `legacy-admin-tls.conf` confirms that the helper ran as `ExecStartPost`. That command inherited `ProtectSystem=strict` and the unit allowed writes only under `/var/lib/cloudwiki`. Its `mktemp` in `/etc/haproxy/certs` therefore failed with `EROFS`.

- Read-only checks on **2026-11-29** found that the active unit definition uses the native Python helper and has no drop-ins. The latest invocation still failed. The host certificate directory is on a writable mount.
- The Docker-issued Certbot lineage still references `/etc/letsencrypt` for its archive and live files, which are stored under `/var/lib/cloudwiki/wildcard/acme` on the host. Certbot logs report a broken lineage. The accepted native configuration also differs from the current configuration at eight paths, which must be reviewed before activation.
- The wildcard certificate is valid until **2027-01-21**. The renewal window opens around **2026-12-22**. See [native wildcard renewal verification](NATIVE-PRODUCTION.md#wildcard-certificate-renewal) for the tracked fix and pre-window checks.

### 3. Minor

- Free space on `/` is ~3.4 GiB (92% used). Docker retirement on ~2026-11-30 will reclaim the retained volumes.
- A stray never-started container `cloudwiki-database-1` (`Created`) exists alongside the retained production containers.

## Docker retirement

`/var/lib/cloudwiki/native-migration/completed.json` records `retain_docker_until` = completion + exactly 604800 s (~**2026-11-30**). `cloudwiki-native-retention.timer` is enabled and runs daily; after the deadline it removes the retained CloudWiki containers and volumes, then disables `docker.service`, `docker.socket` and `containerd.service`. It aborts if unrelated Docker workloads are present.

The `writes-started.json` marker exists, so native data must never be reset from the older Docker copy; recover forward only.

## Release and deploy state

- Farm production checkout `/var/www`: `6d4a736b8` (clean). Local `main`: `650f17648`.
- Panel production checkout `/opt/wiki-admin-panel`: `f63ad02` (clean).
- Prepared native release `033bc8df9…`, currently unused (see open issue 1).
- The installed controller `/usr/local/libexec/cloudwiki-native.py` is byte-identical to `deploy/native/control.py` at its installed revision (hash `4af25c47e7fb64dbedfeef35a56695f2338e16e3e46ca1d860074cf0d78eaf54` at the time of the reload fix).
- `accepted-native-config.json` now exists, so the panel's native deployment branch is legitimately enabled. Deployments come from the single **Deploy** button in `admin.cloudwiki.us`; no CI-success gate or confirmation dialog. Legacy Docker deploy triggers remain restricted behind a repository variable.

## Runtime and data locations

| Purpose | Location |
| --- | --- |
| Native application releases | `/srv/cloudwiki/releases/<commit>` |
| Native release selector | `/srv/cloudwiki/current` (currently → `/var/www`) |
| Native writable state | `/var/lib/cloudwiki-native` |
| Native configuration and secrets | `/etc/cloudwiki` |
| Native environment values | `/etc/cloudwiki/environment.json`, `production.env` |
| Migration inventory and snapshots | `/var/lib/cloudwiki/native-migration` |
| Native MariaDB | `/var/lib/cloudwiki-native/mysql`, TCP 3307, `/run/cloudwiki-db/mysql.sock` |
| Public MySQL bridge | `cloudwiki-mysql-public.service` → `0.0.0.0:3306` → `127.0.0.1:3307` |
| Native Redis | `/var/lib/cloudwiki-native/redis`, loopback 16379 |
| Native Memcached | loopback 11211, 512 MiB |
| Native PHP-FPM | `/run/cloudwiki-php/wiki.sock`, `custom-domains.sock` |
| Native Caddy | loopback HTTP 18088, TLS 18443; private Unix admin socket |
| Native counter | loopback 3001 |
| Native creation events | loopback 8091 |
| Native editor | loopback 8085; home `/var/lib/cloudwiki-native/editor` |
| Native monitoring binaries | `/opt/cloudwiki-native` |
| Native Grafana / Prometheus data | `/var/lib/cloudwiki-native/grafana`, `prometheus` |
| Native monitoring configuration | `/etc/cloudwiki/monitoring` |
| Operator checkout and editor source | `/var/www` |

Retained Docker recovery data:

- Live (now stopped) Docker database volume: `/var/lib/docker/volumes/cloudwiki-chronological-20261122-database/_data`.
- Original Docker application source: `/var/lib/cloudwiki/releases/523bcdfbebbc26db8f2eea01a3ceec62a7fb9917`.
- Earlier Docker rollback source: `/var/lib/cloudwiki/releases/4fa129df8ab1993eead0df38504f2edf25bb6cda`.
- Byte-identical files were hardlinked across releases. **Do not edit release files in place**; change source in Git and prepare a new release.

## GitHub authentication

The Mac's configured token and `gh auth` were invalid. Do not print `git remote -v`; the local farm origin contains a credential-bearing URL.

Use the server GitHub App at `/etc/cloudwiki-deployment/github.json` (root-only: `appId`, `installationId`, `privateKeyFile`; PEM stays on the server). Follow the `installationToken()` pattern in `wiki-admin-panel/deploy/deployment-worker.ts`: sign an RS256 JWT, request a short-lived installation token, supply it via an in-memory `http.https://github.com/.extraheader`, and revoke with `DELETE /installation/token` after publishing. Never print or persist the token.

For local source changes, bundle the new commit, transfer over SSH, fetch into the server checkout, push the exact SHA through the App token, and fast-forward only a clean checkout. Existing bundles live in `/var/tmp/cloudwiki-native-bundles` and may be stale.

## Useful logs

```text
/var/tmp/cloudwiki-native-install.log
/var/tmp/cloudwiki-native-stage.log
/var/tmp/cloudwiki-native-cutover.log
/var/tmp/cloudwiki-native-panel-install.log
/var/tmp/cloudwiki-native-panel-build.log
/var/lib/cloudwiki/native-migration/initialize.log
/var/lib/cloudwiki/native-migration/restore-error.log
journalctl -u cloudwiki-caddy
journalctl -u cloudwiki-php
journalctl -u cloudwiki-mariadb
journalctl -u cloudwiki-wildcard-renew
```

## Historical: issues fixed during preparation

Kept for context; these are resolved.

- Native Caddy reload race: `cloudwiki-caddy.service` is `Type=simple`, so `systemctl start` returned before the admin socket existed. `maintenance()` now waits for the socket (`reload_caddy()` retries up to five times). Fixed at `e43dbc6`, covered by `scripts/tests/test_native_maintenance.py`, and verified with two enable/disable maintenance cycles against the private listener.
- AppArmor additions for the dedicated MariaDB instance (`/etc/apparmor.d/local/mariadbd`).
- MediaWiki must use `host:port` in the server setting; `$wgDBport` does not redirect core connections.
- FPM logs through syslog because it cannot reopen systemd's journal socket via `/proc/self/fd/2`.
- Caddy's selector must match `127.0.0.1:18443` after `default_bind 127.0.0.1`.
- PHP-FPM and Caddy administration use permission-restricted Unix sockets; `cloudwiki-fpm` excludes editor/build accounts.
- Panel builds need an explicit working directory under `systemd-run` when resource-limited.
- Counter native binding uses `APP_HOST=127.0.0.1`.
- The native tunnel uses a dedicated `cloudwiki-tunnel` account.

## Cleanup already performed

- Docker build cache: ~3.5 GB reclaimed.
- Removed only the unreferenced `cloudwiki-numeric-rehearsal-1122_*` and `cloudwiki-numeric-retry-1122_*` test volumes after inspecting mounts.
- Removed the completed source-publication clone from review `cd382ee6-9ca7-496a-a220-6dfb603cae6a`.
- Cleared apt archives.
- Live volumes, Docker source releases, backups, uploads, S3 objects and original images preserved.

## Next actions, in priority order

1. Decide which commit should be live, then re-stage and let the deploy set `/srv/cloudwiki/current` to that release. Do not repoint to `033bc8d`.
2. Verify the native wildcard renewal fix on staging and review production configuration drift before the ~2026-12-22 window.
3. Watch free space until Docker retirement on ~2026-11-30; confirm the retention run afterwards.
4. Remove the stray `cloudwiki-database-1` container during retirement review.
5. After retirement, confirm monitoring, editor, tunnel, queues and public routes again and record the final state.
