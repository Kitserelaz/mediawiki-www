# Native production and Docker development

For checks, isolated tests, Git publication and guarded native rollout of MediaWiki core and extensions, see [System updates](SYSTEM-UPDATES.md).

Production uses the runtime inventory in `/etc/cloudwiki/runtime.json`. The complete farm, counter, editor, tunnel, and monitoring stack runs as `cloudwiki-*.service` systemd units. Development continues through `scripts/farm` and Docker Compose.

Ubuntu 26.04 supplies Redis 8 and Node 22. MariaDB 12.3 LTS uses the official MariaDB Community Server repository. PHP 8.5 comes from [Sury’s signed APT repository](https://packages.sury.org/php/) and Caddy uses its own upstream repository. `/etc/cloudwiki/package-versions.json` records installation-time versions. Use `dpkg-query` for current versions.

## PHP 8.5 updates

On a rebuild, run the [migration procedure](#migration) with `--packages` using Ubuntu’s system Python. The installer bootstraps CA certificates, curl and python3-apt, configures Sury before installing PHP and checks every requested PHP candidate. The full installer also configures the Docker migration. Do not rerun it on a live farm just to refresh PHP.

- The installer verifies the downloaded key against `SURY_KEY_SHA256` and scopes it to `/etc/apt/sources.list.d/cloudwiki-php.sources` with `Signed-By`. If the key changes, verify the new key independently before changing the checksum. The current primary fingerprint is `15058500A0235D97F5D10063B188E2B695BD4743`.
- `/etc/apt/preferences.d/cloudwiki-php` gives priority 700 to the 19 versioned PHP packages, the PHP 8.5 metapackage and Apache module for existing installations, and the required `php-common` and `libpcre2-8-0` dependencies. Other Sury packages have priority −1. Add new extensions deliberately to `PHP_PACKAGES` in `deploy/native/install.py`.
- `/etc/apt/apt.conf.d/52cloudwiki-php` adds the Sury Resolute origin to Ubuntu’s existing unattended upgrades and excludes other versioned PHP branches. Daily APT timers pick up eligible patch and extension updates independently of application deployments. Sury updates include regular bug fixes as well as security fixes.
- The `apt-daily-upgrade.service` drop-in runs `/usr/local/sbin/cloudwiki-php-refresh`. It compares package versions with `/var/lib/cloudwiki-php-refresh/applied`, tests active FPM configurations, restarts active PHP services on the shared beta and production host and checks the production MediaWiki API. Stopped services stay stopped. A failed check leaves the old snapshot for retry. There is no separate PHP timer.

Verify after provisioning with the following commands.

```sh
apt-cache policy php8.5-fpm php8.5-cli php8.6-cli
dpkg-query -W php8.5-fpm php8.5-cli
systemctl is-enabled apt-daily.timer apt-daily-upgrade.timer unattended-upgrades.service
systemctl list-timers apt-daily.timer apt-daily-upgrade.timer
systemctl show apt-daily-upgrade.service -p ExecStartPost
sudo unattended-upgrade --dry-run --debug
```

Expect Sury 8.5.x candidates for FPM and CLI, no Sury candidate for 8.6, and both Ubuntu security and Sury in the allowed origins. A fully updated host can report no eligible upgrades. For failures, check `journalctl -u apt-daily-upgrade.service` and `/var/log/unattended-upgrades/`. After a manual PHP upgrade, run `sudo /usr/local/sbin/cloudwiki-php-refresh` to refresh active services immediately.

## MariaDB 12.3 LTS

Production and beta share the server binary. Each has its own data directory, service and socket.

| Farm | Unit | Socket | Loopback port |
| --- | --- | --- | --- |
| Production | `cloudwiki-mariadb` | `/run/cloudwiki-db/mysql.sock` | 3307 |
| Beta | `wiki-beta-mariadb` | `/run/wiki-beta-db/mysql.sock` | 3507 |

On rebuilds, `install.py --packages` checks the [MariaDB signing key](https://mariadb.com/docs/server/server-management/install-and-upgrade-mariadb/installing-mariadb/binary-packages/gpg) against `MARIADB_KEY_SHA256`. Verify fingerprint `177F4010FE56CA3336300305F1656F24C74CD1D8` before accepting a key refresh. The installer scopes the key to the Resolute 12.3 repository and checks trusted candidates for the server, client, backup tool, libraries and compression providers. It preserves Ubuntu’s AppArmor profile or extracts it from the signed Ubuntu package on fresh hosts. The upstream package supplies an empty profile by default.

The installer masks the stock `mariadb.service` and `mariadb.socket`. It refuses an active stock instance or a different installed server series. Plan a separate host migration if an existing service uses port 3306. The installer does not upgrade existing data directories.

### Automatic patches

`cloudwiki-mariadb.pref` permits the listed packages at `1:12.3.*` and rejects other versions and unrelated MariaDB repository packages. `53cloudwiki-mariadb` adds the signed MariaDB origin alongside Ubuntu and Sury. The daily Ubuntu upgrade schedule determines when patches are installed. A server binary change can cause a brief outage.

The needrestart exception leaves the farm units to the `apt-daily-upgrade.service` post-upgrade hook. `cloudwiki-mariadb-refresh` checks whether a running instance uses an old executable, takes the deployment lock, reloads AppArmor and handles beta before production. It stops active writers, restarts the affected database, checks the version over its own socket and starts the previous writers. Production uses Caddy maintenance during that interval. A failed readiness check leaves writers stopped for operator recovery. Inspect the journal, repair the instance and verify the socket before restoring writers and clearing maintenance. After a manual patch run `sudo /usr/local/sbin/cloudwiki-mariadb-refresh`.

```sh
apt-cache policy mariadb-server mariadb-server-core mariadb-backup
sudo unattended-upgrade --dry-run --debug
sudo journalctl -u apt-daily-upgrade -u cloudwiki-mariadb -u wiki-beta-mariadb --since today
sudo mariadb --no-defaults -S /run/cloudwiki-db/mysql.sock -e 'SELECT VERSION(), @@port'
sudo mariadb --no-defaults -S /run/wiki-beta-db/mysql.sock -e 'SELECT VERSION(), @@port'
```

### Existing native 11.8 databases

Follow the [11.8 to 12.3 upgrade guide](https://github.com/mariadb-corporation/mariadb-docs/blob/main/server/server-management/install-and-upgrade-mariadb/upgrading/upgrading-from-to-specific-versions/upgrading-from-mariadb-11-8-to-mariadb-12-3.md). Rehearse on isolated copies with networking disabled. Use the source version of `mariadb-backup` for backup and prepare. The production farm has about 20,000 tables, so give the backup process a high file limit (131072 during the migration). Test recovery and check free space before cutover.

1. Hold the deployment lock, enable maintenance, pause both farms’ writers and the public SQL proxy, then shut down both instances cleanly. Verify a cold archive of both data directories against the originals. Retain the old packages, profiles and configuration.
2. Install the pinned packages with stock services disabled. Restore and reload the enforced AppArmor profile. Start each custom unit separately, beta first. For each socket run `sudo mariadb-upgrade --no-defaults --socket=SOCKET` followed by `sudo mariadb-check --no-defaults --socket=SOCKET --check-upgrade --all-databases`.
3. Compare application table counts, test a temporary InnoDB write, verify both API responses and review worker health when resuming traffic. Update the runtime inventory. Never start 11.8 on an upgraded data directory. Restore the pre-upgrade archive only before new writes resume. After that point, plan forward recovery to preserve writes.

## Deployment

Production runs directly from `/var/www` (`/srv/cloudwiki/current` is symlinked to `/var/www`). To deploy changes pushed to `origin/main`, fast-forward `/var/www` with `git pull` over SSH and restart the PHP/worker services to clear opcache and long-lived workers:

```sh
sudo -n git -C /var/www -c safe.directory=/var/www pull --ff-only origin main
sudo -n systemctl restart cloudwiki-php cloudwiki-worker
```

You can also trigger a deploy from `https://admin.cloudwiki.us` -> Deployments -> Deploy (which fast-forwards `/var/www` and runs dependency/updater steps under the production lock).

Application data lives under `/var/lib/cloudwiki-native`, with secrets and service configuration under `/etc/cloudwiki`. Because `/var/www` is the active checkout, keep `/var/www` clean (no uncommitted local edits). Configuration drift still requires review.

Deployment preparation leaves the running application untouched. A schema upgrade stops writers, snapshots data, activates the release, runs the updater, and restarts the application. If database work has begun and the upgrade fails, keep maintenance in effect until a forward fix is ready. The deployment worker and panel remain independent of the application.

### Maintenance mode

For planned maintenance, temporarily set MediaWiki's `$wgReadOnly` to a message that explains why edits are paused. The farm also supports `MW_FARM_READ_ONLY=1` in the PHP service environment for web requests. On native systemd, load any temporary environment file after `/etc/cloudwiki/production.env` so it takes precedence. Reload the PHP configuration, verify that wiki pages still load and that MediaWiki rejects edits, then remove the temporary setting and verify writes after maintenance.

MediaWiki's read-only setting covers web requests. Stop background writers and coordinate database access separately when a backup or migration requires a write freeze.

Reserve the Caddy HTTP 503 page that displays “CloudWiki is undergoing maintenance. Please retry shortly.” for break-glass situations where PHP is unavailable or serving wiki requests would be unsafe. The existing native maintenance deployment and snapshot commands invoke that page while they stop writers, including PHP.

## Migration

The initial migration is explicit and has three phases:

```sh
sudo python3 deploy/native/migrate.py cleanup
sudo /usr/bin/python3 deploy/native/install.py --packages --source /var/www
sudo python3 deploy/native/migrate.py stage --commit EXACT_MAIN_COMMIT
sudo python3 deploy/native/migrate.py cutover
```

Cleanup selects only the historical numeric rehearsal volume prefixes after checking every container mount, plus pushed publication clones already ancestral to production HEAD. It does not prune general dangling volumes. The live database is identified from actual mounts, not its name; the chronological database and localization volumes are production data.

Staging creates an isolated MariaDB instance on loopback port 3307. The stock MariaDB unit and socket stay masked. Import application databases from a logical 11.4 export into 12.3, preserving current credentials and creating application grants in the dedicated instance. Do not copy the old mysql system database into the new server.

Cutover places the public wiki in maintenance while admin remains reachable, stops Docker writers and monitoring, transfers final database/Redis/SQLite/filesystem state, and changes HAProxy to the native Caddy listeners. S3 bucket paths and objects are unchanged. Docker images, volumes, and the original data remain intact for seven days; never start both writer stacks.

Before native writes resume, the original Docker stack can be restored from its frozen state. After native writes resume, use forward recovery: starting old database data would lose new writes, and major database/Redis downgrades are not automatic.

The retention timer retires only recorded, stopped migration containers and their unreferenced recorded volumes after seven days and successful health checks. It disables Docker only when no unrelated containers are running. If the Docker CLI has already been removed, it checks that the recorded Docker paths and local runtime state are gone before marking retirement complete. It preserves the active checkout, the two newest distinct recorded releases still on disk, and three complete, checksum-valid native deployment snapshots. Manual backups, unrecognized directories and damaged snapshots are left for operator review. Preview with `sudo python3 /usr/local/libexec/cloudwiki-native-retention.py --dry-run`.

## Daily database recovery

`cloudwiki-mariadb-backup.timer` runs between 02:15 and 02:25 UTC and catches missed runs after boot. The job holds the deployment lock, streams online physical backups from beta and production into separate zstd-compressed files, and uploads one encrypted restic snapshot to `s3://cloudwiki01/backups/native-mariadb/` in Ohio. The two databases have separate capture times. This covers database files, including system tables and grants. Keep uploads, secrets, configuration and other services in separate recovery plans.

The service downloads the snapshot with restic verification enabled, compares the manifest and SHA-256 hashes, extracts each stream and runs `mariadb-backup --prepare`. Allow free space for the largest uncompressed database plus both compressed streams and at least 1 GiB of headroom. Only after both copies pass does it tag the snapshot `verified` and rotate verified snapshots. It keeps the last seven plus 14 daily, four weekly and three monthly recovery points. Failed checks leave pending snapshots for investigation. The separate native retention service never deletes these S3 backups.

```sh
sudo systemctl status cloudwiki-mariadb-backup.timer
sudo journalctl -u cloudwiki-mariadb-backup.service -n 40
sudo cat /var/lib/cloudwiki-db-backup/last-success.json
sudo python3 /usr/local/libexec/cloudwiki-native-mariadb-backup.py --snapshots
sudo systemctl start cloudwiki-mariadb-backup.service
```

On rebuild, restore the original repository password from an independent secure copy to `/etc/cloudwiki-backup/password` (root, directory mode 0700, file mode 0600). Provision the farm's S3 credentials through the usual secret store. Keep the recovery key separate from the bucket and Git. The job uses the farm's S3 access, so anyone with those permissions may also be able to delete backups. The repository does not provide immutable retention. Use `--init` only for an empty repository. Native cutover enables the timer when the password exists. Otherwise enable it after both database services and the password are in place with `sudo systemctl enable --now cloudwiki-mariadb-backup.timer`.

### Restore on an isolated recovery host

Supply authorized S3 access through a private AWS profile or role and install restic, zstd and matching MariaDB 12.3 backup tools. Use an empty, private working directory. Choose a verified snapshot ID, then set `FARM` to `production` or `beta`. Repeat in a separate directory for the other instance.

```bash
set -euo pipefail
umask 077
export RESTIC_REPOSITORY=s3:s3.us-east-2.amazonaws.com/cloudwiki01/backups/native-mariadb
export RESTIC_PASSWORD_FILE=/etc/cloudwiki-backup/password
export AWS_DEFAULT_REGION=us-east-2
restic snapshots --tag verified
restic restore "${SNAPSHOT:?set verified snapshot ID}" --target restored --verify
cd restored
python3 -c 'import json; print("\n".join(v["sha256"]+"  "+k+".xb.zst" for k,v in json.load(open("manifest.json")).items()))' | sha256sum -c -
mkdir prepared
zstd -dc "${FARM:?set farm}.xb.zst" | (cd prepared && mbstream -x)
mariadb-backup --no-defaults --prepare --target-dir="$PWD/prepared"
```

Start the prepared copy with its own data directory, PID, Unix socket, network disabled, replication stopped and event scheduler off. Set ownership to the isolated database service user. Check application counts and run `mariadb-check --no-defaults --socket=SOCKET --check-upgrade --all-databases` before planning any live cutover. Never unpack a backup over running data.

## Operations

```sh
sudo scripts/farm preflight
sudo scripts/farm list
sudo scripts/farm snapshot maintenance-backup
sudo journalctl -fu cloudwiki-php
sudo systemctl status cloudwiki-mariadb cloudwiki-redis cloudwiki-worker
```

To run MediaWiki `maintenance/run.php` directly on native production, pass `MW_SECRETS_FILE=/etc/cloudwiki/secrets/farm.json` as root (without it, `PrivateSettings.php` -> `docker/mediawiki/private.php` falls back to `/run/secrets/farm.json` and fails with `JsonException: Syntax error`):

```sh
sudo -n MW_SECRETS_FILE=/etc/cloudwiki/secrets/farm.json php /var/www/mediawiki/maintenance/run.php getConfiguration --wiki=metawiki --regex='wgAutoCreateTempUser'
```

### Outbound email with Resend

Verify `mail.cloudwiki.us` in Resend and create a sending-only API key scoped to that domain. Set these values in `/etc/cloudwiki/production.env` and mirror them as strings in `/etc/cloudwiki/environment.json` for native operator commands.

```dotenv
MW_EMAIL_ENABLED=1
MW_EMAIL_FROM=noreply@mail.cloudwiki.us
MW_SMTP_HOST=ssl://smtp.resend.com
MW_SMTP_PORT=465
```

Add `smtp_user` with the value `resend` and `smtp_password` with the API key to the existing `/etc/cloudwiki/secrets/farm.json`. Keep the file owned by `root:www-data` with mode `0640`. Restart `cloudwiki-php` and `cloudwiki-worker`, then verify that an email confirmation for a test account arrives and appears in the Resend dashboard.

### Service access

Native network services bind to loopback. PHP-FPM and Caddy administration use permission-restricted Unix sockets, inaccessible to the editor and build accounts. HAProxy retains public ports 80/443; Caddy uses 18088/18443. Counter uses 3001, creation events 8091, and the editor 8085. Grafana and Prometheus retain their existing loopback ports.

Code-server stays available with a 768 MiB ceiling. Builds have a 768 MiB memory ceiling and 80% of one CPU. The editor may restart if an extension exceeds its memory budget. Native service state and application heartbeat health are reported separately in the admin panel. The existing 4 GiB swap remains enabled.

## Wildcard certificate renewal

`cloudwiki-wildcard-renew.timer` invokes the native oneshot twice daily. The native unit bind-mounts the existing ACME tree at `/etc/letsencrypt` inside its service namespace so Certbot can read the Docker-issued lineage's absolute paths. It uses the native DNS credential path. The unit allows certificate writes to `/etc/cloudwiki/tls` and `/etc/haproxy/certs` under `ProtectSystem=strict`. The helper checks accepted hashes for the TLS files it manages and for the HAProxy configuration before updating the primary certificate. It reloads Caddy's running configuration through its Unix socket, so pending on-disk Caddy edits stay pending.

`cloudwiki-edge-renew@nozomi.wiki.timer` independently renews the Let's Encrypt certificate for `nozomi.wiki` and `*.nozomi.wiki` with the zone-scoped credential in `/var/lib/cloudwiki/wildcard/credentials/nozomi.wiki.ini`. The service installs renewed PEMs in `/etc/cloudwiki/tls/nozomi.wiki` and refreshes Caddy. HAProxy passes these TLS connections to Caddy.

### Wiki hostnames

Production sets `MW_WIKI_DOMAIN=nozomi.wiki` for built-in wiki URLs and uses the registry's stored canonical URL for each wiki. `MW_DOMAIN=cloudwiki.us` supplies the infrastructure zone for the admin panel, monitoring, and the Cloudflare for SaaS integration. The native Caddyfile imports `nozomi-edge.caddy` before `wildcard.caddy`. The legacy HTTPS wildcard imports `nozomi_legacy_wiki` after its beta route, and the legacy HTTP wildcard imports `nozomi_legacy_http`. Both redirect legacy article links directly to HTTPS `/w/` URLs. The shared login path and public PHP entry points retain their original paths. Keep both certificate timers active. Customer-owned wiki hostnames continue through the existing custom-domain registry and SaaS tunnel.

Built-in Nozomi wikis default to `/` for the Main Page and `/w/$1` for other articles. New wikis inherit the root setting without a ManageWiki settings row. An explicit ManageWiki value takes precedence.

Native Nozomi cache purges require `MW_CACHE_PURGE=1` and a dedicated token in `/etc/cloudwiki/secrets/nozomi-cache-purge-token` (root:www-data, 0640) with Cache Purge permission only on nozomi.wiki. The infrastructure credential is never used for this zone. Verify an actual purge before enabling HTML caching. The Cloudflare rule covers anonymous HTTPS GETs on single-label Nozomi wiki hosts under `/w/` without queries, cookies, Authorization, percent-encoded ASCII bytes or dots in the path. Allow literal namespace colons for content pages only. Keep special pages and Anubis challenge responses out of the cache. UTF-8 title bytes are eligible. The rule rejects escapes starting with `%0` through `%7` so encoded ASCII delimiters remain excluded. Exclude service, login and auth hosts. Keep exclusions in sync with `docker/mediawiki/nozomi-cache.php` and `deploy/native/nozomi-edge.caddy`. Respect origin cache headers and bypass if absent. The origin checks the canonical host and public, undeleted registry row on each cache fill, limits HTML in MediaWiki content namespaces (including main) to 900 seconds and rejects shared caching when the purge configuration is missing. CreateWiki purges affected Nozomi hosts after privacy, deletion and domain changes commit. For out-of-band changes, disable eligibility, purge the host and verify a fresh request. Follow the same sequence to roll back caching.

### Two-factor authentication for privileged access

MediaWiki checks `wgRestrictedGroups` when granting and evaluating membership. All wikis require 2FA for `checkuser` and `suppress`. Meta also requires it for `electionadmin`, `global-admin`, `interface-admin`, `techteam` and `trustandsafety`. The legacy `metawikibeta` override omits `electionadmin`. An unenrolled member keeps their membership and can sign in to enroll at Special:AccountSecurity. MediaWiki withholds the restricted group until the condition is met.

The farm also checks `wgFarmTwoFactorRights` in `FarmPermissionHooks.php` after local, global and delegated grants. This preserves the per-right restrictions in `ConfigSettings.php`, including the two additional JavaScript rights on Meta. Unrelated staff rights remain available. Development fixtures retain the LookupUser check only.

Run `php docker/tests/farm-permission-hooks.php` and `php docker/tests/farm-permission-policy.php` from the checkout. In a native MediaWiki maintenance eval session, run `require "/var/www/docker/tests/farm-two-factor.php";` to validate local and cross-wiki 2FA conditions.

### Shared login

Shared login runs at `auth.nozomi.wiki`. Keep both the shared-host handler in `deploy/native/nozomi-edge.caddy` and the corresponding auth matcher in `docker/caddy/wiki.caddy` when rendering the native configuration. Preserve the `/<database>/wiki/` and `/<database>/w/` paths and disable caching on dynamic authentication responses. The old `auth.cloudwiki.us` endpoint forwards requests to the new host. Discord still uses its registered `https://auth.cloudwiki.us/metawiki/wiki/Special:DiscordCallback` for both authorization and exchange. The browser follows a temporary redirect to the new host where the transaction cookie is validated. Remove the registered URI override only after the new URI has been registered with Discord.

Existing and future built-in wikis load `WikiAutoLogin.php` on the registered canonical hostname. A named login sets the Secure, HttpOnly, SameSite=Lax `NozomiLoggedIn=1` hint for 30 days on `nozomi.wiki`. Session and credential cookies remain host-only. Logout and an expired central session clear the hint.

For ordinary top-level GET article visits, an anonymous visitor with the hint is redirected through CentralAuth before page rendering and private read checks. CentralAuth keeps the canonical return URL behind a short-lived token. On return, the wiki strips the added query parameters and enforces normal read permissions using the actual session. The hint and return status grant no access. The host-only `__Host-NozomiLoginChecked` cookie throttles repeated attempts for 60 seconds. A return marker also prevents loops when cookies are blocked. Guests without the hint and users already signed in locally skip the redirect. Editing, special pages, APIs and custom domains retain their own flows.

Run `require "/var/www/docker/tests/wiki-autologin.php";` in the native testwiki maintenance eval console and `node --test docker/tests/wiki-autologin.test.cjs` from the checkout. For HTTP checks, send `Sec-Fetch-Dest: document` and `Sec-Fetch-Mode: navigate` with a fresh cookie jar. Compare a guest request with one carrying only the hint. The latter should get an uncacheable 302 to `auth.nozomi.wiki`, clear the stale hint and return to the original page or access denial. Neither case should load the background login script.

The Nozomi creation form accepts single internal hyphens. For example, `example-url.nozomi.wiki` uses `exampleurlwiki` and reserves every spelling that maps to that database. The stored `wiki_url` retains the chosen spelling. CreateWiki publishes empty, readable `cw_cache/.alias-<database>` markers with the database lists. Caddy checks for these markers on both farm domains and forwards only matching requests to `docker/mediawiki/wiki-alias.php`. The handler rechecks `databases.php` before issuing a 308, so a stale marker cannot redirect to a deleted wiki or customer domain. Only the spelling without hyphens redirects to the chosen spelling.

When installing these routes, deploy the PHP changes first, refresh the CreateWiki database lists with `CreateWikiDataStore::resetDatabaseLists(true, true)` in the farm runtime, and validate and reload the native edge configuration. Future creations publish markers during normal provisioning. To test validation with fixture names, run `require "/var/www/docker/tests/wiki-subdomains.php";` in the Meta maintenance eval console.

Private wikis require read access to their Main Page on every domain. To publish a landing page, add its exact title to **ManageWiki → Additional settings → Permissions → Whitelist Read**. This also makes its history public. Review regular expression exceptions as well when making a page private again. The home page URL setting controls link generation independently of these permissions.

The offline verification runs from the checkout.

```sh
python3 -B -m unittest discover -s scripts/tests -p test_native_renewal.py
php docker/tests/main-page-root.php
```

The tests use disposable certificate fixtures and stub external commands. They cover the staging Certbot arguments, the HAProxy write preflight, certificate replacement, and rollback on HAProxy validation failure.

For an end-to-end dry run, use a disposable Ubuntu staging host with the native paths, a staging wildcard lineage, and DNS credentials scoped to a staging zone. Install a separate oneshot on that host.

```sh
sudo install -m 0644 deploy/native/renew.py /usr/local/libexec/cloudwiki-native-renew.py
sed '/^ExecStart=/s/$/ --dry-run/' deploy/native/cloudwiki-wildcard-renew.service |
  sudo tee /etc/systemd/system/cloudwiki-wildcard-renew-dry-run.service >/dev/null
sudo systemd-analyze verify /etc/systemd/system/cloudwiki-wildcard-renew-dry-run.service
```

After reviewing the installed files, establish the staging host's accepted native configuration baseline, then run the oneshot.

```sh
sudo systemctl daemon-reload
sudo systemctl start cloudwiki-wildcard-renew-dry-run.service
sudo journalctl -u cloudwiki-wildcard-renew-dry-run.service -n 30
```

This exercises the service's mount namespace and Certbot against Let's Encrypt staging. Certbot writes staging state and logs and temporarily changes staging DNS challenge records. The helper skips certificate installation, proxy reloads, and baseline updates in this mode. [Certbot dry-run behavior](https://eff-certbot.readthedocs.io/en/stable/using.html#certbot-command-line-options)

On an already-native host, the renewal-specific update consists of installing `deploy/native/renew.py` at `/usr/local/libexec/cloudwiki-native-renew.py` and `deploy/native/cloudwiki-wildcard-renew.service` at `/etc/systemd/system/cloudwiki-wildcard-renew.service`, then running `systemctl daemon-reload`. Review existing drift and reconcile the accepted native configuration baseline with the reviewed changes, including the two installed files. The existing timer picks up the updated unit on its next run.
