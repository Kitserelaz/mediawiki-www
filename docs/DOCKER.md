# Docker development and deployment

For opt-in blue-green public-asset deployments, release classification, the
one-time gateway conversion, and recovery, see [zero-downtime deployments](ZERO-DOWNTIME.md).

This candidate packages MediaWiki 1.46.3 on PHP 8.4.28 with the pinned CreateWiki/ManageWiki upgrade and Moe-Counter. It preserves the supplied catalogue with explicit component source/dependency ports recorded in `upgrade-targets.json` and the source-port reports. Application base images use immutable multi-platform digests, and the PHP build resolves apt packages against the signed Debian snapshot dated 2026-11-19; update these deliberately and rebuild both architectures. The container has one core runtime (1.46); historical per-wiki version metadata does not select additional code installations. Component versions, installed Composer package identities, PHP requirements, local patch hashes, and lockfile hashes are recorded in `dependency-inventory.json`; regenerate with `python3 scripts/inventory.py` after intentional dependency changes.

The PHP image includes pinned APCu 5.1.28 with 128 MB of server-local cache for
ResourceLoader and other local-cache consumers. OPcache caches PHP bytecode;
Memcached remains the farm's main object cache. APCu is enabled for FPM and
keeps its default disabled state for CLI. Verify the actual FPM cache across
requests with:

```sh
docker compose exec -T php python3 - < docker/tests/local-cache.py
```

Fresh wiki-creation regression checks (including digit-prefixed wiki names) run
with `python3 docker/tests/creation.py`. They create three new local test wikis
per invocation and leave them inspectable. See [WIKI-CREATION-TESTS.md](WIKI-CREATION-TESTS.md)
for coverage and the worker identifier fix.

Run the ManageWiki extension smoke suite with the local PHP image and development
secrets from `scripts/farm setup`.

```sh
python3 scripts/test-testwiki-extensions.py --search
```

The suite creates a disposable Compose farm and boots its Test Wiki once per
non-disabled catalog extension with its required dependencies. Each case checks
registration and calls the siteinfo API. The suite exercises startup using the
ManageWiki cache. Schema installation and extension-specific features need their
own tests. Repeat `--extension KEY` to select cases. Omit `--search` to use the
default development profile, which disables CirrusSearch.

## First local start

Playwright is a pinned development dependency of the repository root. Install
and run the browser tools from `www/`:

```sh
npm ci
npm run playwright:install
npm run test:browser
npm run test:creation-timing
```

Local browser binaries persist in the ignored `docker/.browsers/` directory;
there is no need to set a temporary browser path. Explicit
`PLAYWRIGHT_BROWSERS_PATH` overrides are still supported, and CI keeps its
standard browser cache. The browser tests are an npm workspace under
`docker/tests`, sharing the root dependency installation and `package-lock.json`.
`npx playwright test --list` also works directly from the root.

Install and start Docker Desktop (Compose 2.24.4+ is required for the production override). Keep at least 20 GiB free on the drive holding Docker’s disk image; placing the checkout on another drive does not move Docker storage. The helper builds images sequentially to limit peak resource use. From the workspace root:

```sh
scripts/farm setup
scripts/farm build
docker compose --profile dev up -d database redis memcached mailpit
scripts/farm init
scripts/farm up
scripts/farm certificate
scripts/farm smoke
```

Open https://test.localhost, https://meta.localhost, https://login.localhost, and https://counter.localhost. `auth.localhost` serves shared authentication routes, not a wiki homepage. Local email is captured at http://localhost:8025. The admin username defaults to `Admin`; read the generated password from `docker/secrets/admin-password`. Fresh initialization retains the core administrator groups and does not assign the retired `steward` role. Existing staff roles are managed separately. Production retains the other configured group and permission two-factor requirements; enroll at `Special:OATHManage` when required and save recovery codes privately.

Caddy issues individual local-hostname certificates through its persistent internal CA. This avoids relying on browser acceptance of a second-level `*.localhost` wildcard certificate. The on-demand permission endpoint allows only `localhost` names and is not published. `scripts/farm certificate` exports the public CA certificate only. On macOS, trust it once with:

```sh
sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain docker/secrets/local-ca.crt
```

On Linux import this certificate with your distribution's CA tools; Firefox may require importing it in its own Authorities store. Certificate trust is a host-level action, not performed by setup. The smoke test trusts this specific certificate without modifying the host trust store. Use a browser that resolves `*.localhost` to loopback; for tools without this behavior, use explicit loopback mappings. Do not add public DNS records for local development.

Choose how PHP source is supplied with `MW_CODE_MODE=image` (the default) or
`MW_CODE_MODE=bind` in your environment file. The `scripts/farm` commands and
`scripts/snapshot` select `compose.bind.yaml` automatically in bind mode. Use
`scripts/farm compose ...` for other Compose commands so they select the same mode.

For development, prepare the checkout once and set `MW_CODE_MODE=bind` in `.env`:

```sh
scripts/farm prepare-source
scripts/farm up
# After editing PHP or worker code, clear FPM OPcache and restart loaded workers:
scripts/farm reload-code
```

`MW_SOURCE_DIRECTORY` defaults to this checkout in development. It can point to
another prepared project directory; quote paths containing spaces. The complete
MediaWiki tree, runtime secret loader, and farm scripts are read-only mounts in
PHP, workers, the provisioner, and maintenance commands. The queue maintenance
service receives the matching runner scripts. Caddy receives resources, extension
assets and skins from that same directory. Uploads, caches, dumps and databases
remain in their writable named volumes. The counter continues to use its image.

### Container-local development provisioner

On macOS, the provisioner can avoid repeated bind-mount reads while retaining
live source updates. With `MW_ENV=development` and `MW_CODE_MODE=bind`, set
`MW_PROVISIONER_SOURCE=sync` in `.env`, then run:

```sh
scripts/farm up
# Keep this running in a second terminal while editing:
scripts/farm watch-code
```

This requires Compose 2.32.2 or later. The provisioner initially copies the
current checkout into container-local storage before receiving jobs. Compose
Watch then sends file changes and deletions to a local staging directory.
Publication takes an exclusive lock; the consumer holds the matching shared
lock during each dispatch. An active creation finishes with its existing code,
and the persistent consumer reloads before receiving work with the new code.
Source edits do not restart the container or interrupt an active creation.
The web container and other services retain their normal bind mounts.

Uploads, caches, dumps, Git directories and credential files are excluded.
`PrivateSettings.php` always points to the farm's runtime secret loader.
The sync controller runs as root to update image-owned source; PHP jobs still
run as `www-data`. Host input mounts are read-only and are used only to seed
the local copy. Watch must remain running for subsequent edits to propagate;
starting it again performs an initial reconciliation. Container recreation
also seeds from the current checkout, so it does not depend on a stale image.

PHP extensions and OS dependencies still require an image rebuild. Changes to
the synchronization controller or Compose configuration require recreating the
provisioner. Set `MW_PROVISIONER_SOURCE=bind` and recreate it to return to direct
mounts. This mode is rejected outside development and never changes farm data.
Run `python3 docker/tests/provisioner-source.py` for source publication checks.
With Watch running, `python3 docker/tests/provisioner-sync.py` verifies real
file creation, editing, deletion and publication waiting for a dispatch lock.

The default production bind strategy (`MW_BIND_STRATEGY=versioned`) requires a
prepared directory named for its full commit SHA,
with a matching `release.json` marker. The deployment pipeline exports only tracked
source from the tested commit into `/var/lib/cloudwiki/releases/COMMIT` before
stopping traffic, then records that directory in `MW_SOURCE_DIRECTORY`. This strategy never
binds the moving production checkout. For explicit live checkout editing, see
the live production editing section below. Changing release paths recreates the source
consumers, clearing cached PHP and worker code. Set `MW_CODE_MODE=bind` in
`.env.production` to opt in for the next successful deployment, or `image` to
return to packaged code on the next deployment. Both settings preserve farm data.
After reviewing an intentional production configuration edit, acknowledge it with
`sudo python3 /usr/local/libexec/cloudwiki-deploy-production.py --accept-config`
before retrying deployment. Unacknowledged edits block automatic deployment.

For an explicitly managed production source release using an existing compatible
runtime image, prepare it with:

```sh
scripts/farm prepare-source --commit FULL_COMMIT_SHA --directory /var/lib/cloudwiki/releases/FULL_COMMIT_SHA
# Set MW_SOURCE_DIRECTORY to that directory and MW_CODE_MODE=bind in .env.production.
sudo python3 /usr/local/libexec/cloudwiki-deploy-production.py --accept-config
scripts/farm --env-file .env.production compose up -d --no-build
```

Code edits do not rebuild the underlying PHP runtime. PHP extensions, operating
system packages and counter dependencies still require an image build. Automatic
CI continues to build and test images in either mode; this setting selects the
runtime source and does not bypass the release checks. Schema/configuration
changes still require the explicit updater and coordinated maintenance procedure.
The old `compose.development.yaml` remains available for legacy partial mounts.

## Configuration and storage

Copy `.env.example` to `.env` or run setup. `MW_DOMAIN`, `MW_BETA_DOMAIN`, and `MW_REALM` replace host-name-based deployment assumptions. Local database names remain `metawiki`, `testwiki`, and `loginwiki`. Local URL overrides are in memory; restoring production metadata does not rewrite its stored domain values.

`docker/secrets/farm.json` holds `db_password`, `secret_key`, `upgrade_key`, and optional `smtp_user`, `smtp_password`, `hcaptcha_site_key`, `hcaptcha_secret_key`, `matomo_token`, `cloudflare_zone`, `cloudflare_token`, and `discord_webhook`. Existing secrets are never replaced by setup. Restoring an existing farm requires its original signing/session keys and OAuth key pair; generating replacements invalidates sessions or tokens. A new production farm generates its own credentials in a separate directory with `setup-production`. Runtime files are excluded from images. The host secrets directory is mode 0700; files must be readable by container service users on Docker Desktop.

`MW_UPLOAD_ROOT` and `MW_DUMP_DIRECTORY` set container storage paths and volume destinations; keep these absolute and consistent for every farm service. Database and Redis persistence, uploads, CreateWiki metadata, localization caches, dumps, counter data, and Caddy certificate state use named volumes. Never use `docker compose down -v` for routine shutdown. `scripts/farm stop` preserves everything. MariaDB is internal; only the reverse proxy and the loopback Mailpit UI publish ports.

Optional S3 upload storage for `cloudwiki01` in Ohio is documented in [S3.md](S3.md). It remains disabled until credentials and existing uploads are ready.

The app database user has database-level privileges for `*wiki`/`*wikibeta`, `wikidb`, `centralauth`, and `incidents` so CreateWiki can provision wiki schemas. Database root credentials are mounted only in the database and explicit initialization service. Before restoring databases outside these conventions, extend grants deliberately.

Moe-Counter uses `DB_PATH=/app/data/count.db`; outside Docker its original `count.db` default is retained. Use one counter replica: SQLite and the process-local read/update queue do not provide distributed increments. MongoDB remains available through Compose variables `COUNTER_DB_TYPE=mongodb` and `COUNTER_DB_URL` (mapped to the app's `DB_TYPE` and `DB_URL`), but adding replicas still requires atomic database increments.

CheckUser shared-index routing, existing-data consolidation and the isolated
one-pass provisioning prototype are documented in [CHECKUSER-ROUTING.md](CHECKUSER-ROUTING.md).

## Redis queue maintenance

`worker` executes ready jobs and the dedicated `provisioner` initializes new wikis.
Both use durable Redis Streams wake-ups; see [STREAM-DISPATCH.md](STREAM-DISPATCH.md).
The separate `jobchron` service
runs Wikimedia's pinned `redisJobChronService` to release delayed jobs, recycle expired
claims, abandon jobs that exhaust their attempts, and prune old abandoned records.
All three services must run for a complete queue/provisioning lifecycle. Chron connects only to
this stack's internal Redis; it has no farm secrets, database credentials or upload mounts.

The pinned upstream subset and license are in `docker/mediawiki/jobrunner`;
`SOURCE.json` separately records the local atomic stream-notification patch.
`SOURCE.json` records commit `09f30782077b6101871fa95715f7181391d20486` and file hashes,
checked by `scripts/verify-checkout.py`. The adapter uses `wikimedia/ip-utils` 6.0.3
from the existing MediaWiki Composer lock. No dependencies are resolved at startup.

The baked policy is `docker/mediawiki/jobchron-policy.json`: three total attempts,
a one-hour ordinary claim timeout, and one day for `DataDumpGenerateJob` and
`webVideoTranscode`. Choose per-type timeouts longer than legitimate job execution;
these are not execution time limits. Recovery provides at-least-once execution and
can repeat work after an interrupted acknowledgement. Review long-running custom
jobs and make their side effects safe to retry. To override the policy, mount a JSON
file into `jobchron` and set its `MW_JOBCHRON_POLICY` to that container path. Keep one
chron replica per stack. Leave `daemonized=true` in the Redis queue configuration.

Run `docker compose logs jobchron` and `docker compose ps jobchron` to inspect it.
The health check requires a successful maintenance pass within 120 seconds, rather
than merely a live process. Repeated Redis failures eventually make it unhealthy;
Docker restarts an exited service, but does not restart it solely for being unhealthy.
Monitor unhealthy status and overdue/claimed/abandoned job counts. Snapshot tooling
stops chron alongside the worker before backing up Redis.
The service explicitly uses `SIGTERM` for shutdown because the PHP-FPM base image's
default `SIGQUIT` is not handled by the chron daemon.

For an existing queue, inspect old claims before first startup: chron can immediately
retry expired claims or abandon those already at the attempt limit. A record's age
alone does not establish that its work is safe to repeat. Keep the previous image
tag for rollback; stop chron to suspend maintenance without deleting queued work.

`JOBCHRON_IMAGE` optionally selects a separate tested PHP image for chron, allowing
an independent rollout while existing web/worker containers retain their images.
It defaults to `MW_IMAGE`. Keep either image pinned in deployment configuration.
After rebuilding the PHP image, start the service with
`docker compose up -d --no-deps jobchron` (Redis must already be healthy). The isolated
acceptance check is `python3 docker/tests/jobchron.py --image YOUR_PHP_IMAGE`; it creates
and removes its own private project/volumes and tests actual MediaWiki NullJobs,
delayed release, claim recovery after SIGKILL, retry exhaustion, Redis restart,
heartbeat failure/recovery and graceful shutdown. It never targets an existing farm.

## Initialization, jobs, and optional services

`init` is explicit and rerunnable. A successful fresh seed is recorded; repeating it does not reset accounts or data. On a partial failure fix the cause and rerun. Ordinary startup never updates schemas. Fresh initialization also persists ManageWiki default permissions and namespaces, so metadata rebuilds preserve edit/upload access. The separate bootstrap config loads extension schemas without requiring a working farm cache. `scripts/farm update` explicitly updates every registered wiki and rebuilds metadata. Take a backup first.

After a new wiki's registration commits, the creator prepares its shared-list and
ManageWiki metadata using its existing services. The provisioner validates a
receipt and launches the target updater directly. Missing or changed metadata
retains the separate metawiki repair process. The provisioning log identifies
the selected path as `Provisioning metadata: creator` or `repair`.
Completion also includes the localized main page, requester attachment and local
roles. These tasks use durable creation context and a retry checkpoint, so they
can finish if the creator exits during metadata preparation.
See [the dispatch lifecycle](STREAM-DISPATCH.md) for handoff and recovery details.
`npm run test:creation-timing` records this path alongside real creation timings;
`python3 docker/tests/metadata.py FRESH_PRIVATE_FIXTURE` exercises the repair and
HTTP privacy guard using a private fixture from `docker/tests/creation.py`.

Core and CentralAuth sessions use persistent Redis storage in Docker. Migrating the legacy SQL session backend requires users to sign in again; signing keys and accounts are preserved.

Workers block on Redis Streams and process bounded batches of signaled work. New wikis join automatically. CreateWiki publishes provisioning events; the dedicated provisioner installs their complete baseline and enabled-extension schemas before they serve traffic. Only these explicitly pending creations are initialized automatically. Existing wiki upgrades remain explicit. A single scheduler refreshes metadata hourly; no automatic wiki inactivity/deletion jobs are enabled. For an existing farm, carry over the inventoried production maintenance schedule in `docker/maintenance.json`. A new farm starts with the hourly metadata refresh; add other maintenance jobs deliberately. Each entry specifies a unique `name`, `interval_seconds` (at least 60), an argument-array `command`, and `per_wiki` to append the current wiki. Commands run without a shell. Logs go to `docker compose logs`; inspect service health with `docker compose ps`. A failed init, unhealthy PHP service, repeated worker failures, or growing job queue requires attention.

The scheduler checks ArchiveWikiImport reports under `MW_DUMP_DIRECTORY/archive-wiki-import` each minute. It launches MediaWiki for queued or running imports, new wiki directories and uncertain reports. The first pass after each UTC hour boundary checks all non-deleted wikis as a safeguard. Keep the directory key in `docker/mediawiki/archive-recovery.php` aligned with RunStore and the farm’s empty database prefix. Verify selection with `php docker/tests/archive-recovery.php` and inspect scheduler logs for `Archive recovery scan` and `Archive recovery full`.

Search is optional. The internal profile pairs Elasticsearch 7.10.2 with the [pinned CirrusSearch REL1_46 release](upgrade-targets.json) on MediaWiki 1.47. Keep this service on the internal network. CirrusSearch REL1_47 requires OpenSearch. Test a new backend and rebuild its indexes before changing branches.

Run the backfill and its queued writes with the same extensions enabled. When switching development profiles, finish any pending search jobs while the original namespaces and content models are available.

```sh
MW_SEARCH=1 docker compose --profile dev --profile search up -d
# Run index configuration and initial indexing for every selected wiki:
docker compose exec php php maintenance/run.php /var/www/mediawiki/extensions/CirrusSearch/maintenance/UpdateSearchIndexConfig.php --wiki=testwiki
docker compose exec php php maintenance/run.php /var/www/mediawiki/extensions/CirrusSearch/maintenance/ForceSearchIndex.php --wiki=testwiki --skipLinks --indexOnSkip
docker compose exec php php maintenance/run.php /var/www/mediawiki/extensions/CirrusSearch/maintenance/ForceSearchIndex.php --wiki=testwiki --skipParse
# Backfill schedules index-write jobs; workers must also run with MW_SEARCH=1.
docker compose exec php php maintenance/run.php runJobs --wiki=testwiki --maxjobs=1000 --maxtime=120
```

The optional legacy Elasticsearch image uses AMD64 emulation on ARM hosts. Search rebuilds from the databases; its volume is not the authoritative backup. Remote file repositories are disabled locally unless `MW_REMOTE_REPOSITORIES=1`; global user pages use the local meta wiki. CAPTCHA, analytics, Discord notifications, Cloudflare purging, and production SSL provisioning are disabled locally. Both development and production enable integrations explicitly: `MW_ANALYTICS=1`, `MW_NOTIFICATIONS=1`, `MW_CACHE_PURGE=1`, and `MW_CAPTCHA=1` require their corresponding runtime credentials and services. With notifications enabled, the Discord webhook comes from `discord_webhook` in the farm secrets file, falling back to `MW_DISCORD_WEBHOOK`. Matomo also requires its database and deliberately configured grants; it is not provisioned by a default fresh install. SMTP uses `MW_EMAIL_ENABLED`, `MW_SMTP_HOST` and `MW_SMTP_PORT`. Review [extension runtime requirements](EXTENSION-DEPENDENCIES.md) and the manifest inventory: LDAP requires an LDAP server; Math and other optional integrations may require separate services beyond installed PHP packages.

## Backup and restore

Stop web traffic and workers, or use a coordinated write freeze, for a consistent cross-database and uploads snapshot. Each individual database dump uses a transaction; that alone does not make all databases and files atomic.

```sh
scripts/snapshot pre-upgrade
```

Coordinated snapshots contain one SQL file per registered wiki plus `wikidb` and `centralauth`, archives of uploads, generated dumps, Redis, counter data, and Caddy state, a manifest, and a private copy of signing/database/OAuth secrets. The snapshot script stops every writer and restarts services only after success. Copy this directory off-host together with the exact image tags/digests, runtime configuration, original OAuth keys, farm secret key, any externally managed databases such as incidents. Raw `scripts/farm backup` is a lower-level command: stop all writers first and separately preserve signing secrets. Cache files are derived and regenerated.

Restore into a separate Compose project with empty volumes. Supply the matching original runtime secrets first; restore requires empty target databases, uploads, dumps, and restored queue/counter/certificate volumes:

```sh
COMPOSE_PROJECT_NAME=cloudwiki-rehearsal docker compose up -d database memcached
COMPOSE_PROJECT_NAME=cloudwiki-rehearsal scripts/farm restore /backups/pre-upgrade
COMPOSE_PROJECT_NAME=cloudwiki-rehearsal docker compose up -d redis
COMPOSE_PROJECT_NAME=cloudwiki-rehearsal scripts/farm update
```

The uploads archive and SQL files must be trusted operator backups. When moving an existing deployment, export its current data into this manifest layout. A fresh deployment uses explicit initialization instead. Preserve historical/custom database names and their grants.

For Moe-Counter, stop the counter, copy its SQLite database into the counter volume as `count.db`, set ownership to UID 1000, then restart. Copy any SQLite journal/WAL state consistently using SQLite's backup facility or a clean shutdown. Do not copy an actively written raw database.

## Production rehearsal and cutover

For a **new farm**, start production with distinct credentials and empty volumes. For an existing farm upgrade, follow [the coordinated upgrade and recovery runbook](CREATEWIKI-MANAGEWIKI-UPGRADE-RUNBOOK.md) and preserve its existing data and credentials. Choose a domain you control and review the generated environment file before starting the public proxy:

```sh
scripts/farm setup-production --domain YOUR-DOMAIN --env-file .env.production
scripts/farm --env-file .env.production build
scripts/farm --env-file .env.production init-production
# Review public hostnames, ACME contact, DNS, image references and integration settings first.
scripts/farm --env-file .env.production up
```

Setup writes separate `docker/secrets-production` credentials and does not deploy anything. Keep `.env.production` separate from the local `.env`; pass it to every production helper invocation. `init-production` refuses a target with existing databases, uploads or dumps, supports resuming an interrupted initialization with matching settings, and records completion so repeating it preserves accounts and data. Ordinary startup never installs or migrates schemas. Production email starts disabled (`MW_EMAIL_ENABLED=0`); configure SMTP before enabling it. Legacy branding and RequestSSL host provisioning are off for this fresh configuration; Caddy manages the declared public hosts.

For an **existing** deployment, obtain the server version/grants, all database and uploads backups, signing/OAuth keys, web/private-file rules, domain inventory, maintenance schedules and integration settings. Restore those matching credentials and data instead of using `init-production`. Confirm MariaDB compatibility in an isolated restore before cutover. That migration procedure is retained for future moves and disaster recovery; absent historical backups do not block initializing this new farm.

Validate without starting services:

```sh
docker compose --env-file .env.production config --quiet
```

Caddy publishes public 80/443. Explicit service hosts and the optional farm wildcard follow their configured TLS policies. Cloudflare terminates public TLS for new self-service hostnames. Caddy still validates all hostname claims before serving wiki traffic.

### Self-service custom domains

1. Deploy with `MW_CUSTOM_DOMAINS_ROUTING=0` and `MW_CUSTOM_DOMAINS_ENABLED=0`. Run `scripts/farm update` so all custom-domain tables exist before enabling routing. Legacy direct claims still use Caddy's public listener. Preserve manually configured hosts in `MW_PUBLIC_HOSTS` and their existing wiki metadata.
2. Enable Cloudflare for SaaS for the farm zone. Create a dedicated [locally managed Cloudflare Tunnel](https://developers.cloudflare.com/tunnel/features/locally-managed-tunnels/create-local-tunnel/). Configure a proxied `fallback.cloudwiki.us` CNAME pointing to the tunnel and set it as the SaaS fallback origin. Create a proxied CNAME for `custom-domains.cloudwiki.us` pointing to that fallback, or set `MW_CUSTOM_DOMAINS_TARGET` to the chosen customer-facing name. The tunnel forwards the original request hostname to the unpublished Caddy port 8082. Cloudflare manages the public certificate.
3. Store the tunnel credential JSON as a root-owned `0600` file at `/var/lib/cloudwiki/custom-domains/cloudflare-tunnel.json`. Prepare a scheduler-readable copy of the zone-scoped **SSL and Certificates Write** API token on the VPS:

   ```sh
   sudo install -o root -g 33 -m 0640 \
     /var/lib/cloudwiki/custom-domains/cloudflare-api-token \
     /var/lib/cloudwiki/custom-domains/cloudflare-runtime-token
   ```

   Append `compose.cloudflare-saas.yaml` to the existing production `COMPOSE_FILE` and set `MW_CLOUDFLARE_SAAS_ZONE_ID` and `MW_CLOUDFLARE_TUNNEL_ID`. The scheduler, the PHP runtime, and the worker receive the API token so cache purging can reuse it; the token must allow **Cache Purge** in addition to **SSL and Certificates Write**. No separate `cloudflare_token` in `farm.json` is required, and `cloudflare_zone`/`cloudflare_token` still take precedence when present. The overlay places Caddy and the connector on a dedicated bridge. Caddy accepts the visitor IP header from the connector's address and passes the normalized address to MediaWiki. Review the configuration fingerprints when installing the overlay.
4. Pilot a subdomain and a flattened apex with real DNS. Use a CNAME, flattened CNAME, ALIAS, or ANAME pointing at the SaaS target as appropriate. CloudWiki waits for the owner's TXT record, both Cloudflare activation statuses, and a successful HTTPS probe through the tunnel before switching the wiki's primary address. Set both feature flags to `1` in the environment where you want to open self-service, and recreate the PHP and scheduler services. Failed checks retry through the scheduler. Removal and cancellation disable the route immediately and queue removal of the Cloudflare registration.

The farm has 25 custom-domain slots shared by all wikis. Active domains, manually assigned custom hostnames, and pending requests with a verified hostname claim occupy slots. Removing a domain or cancelling or expiring a pending claim frees its slot.

Set `MW_CUSTOM_DOMAINS_ENABLED=0` to pause new setup and activation. While `MW_CUSTOM_DOMAINS_ROUTING=1`, existing domains can renew, serve traffic, and be removed. Before disabling routing or rolling back to an older release, remove managed domains on Meta and verify their built-in addresses serve again. Keep the legacy RequestSSL workflow disabled when self-service is enabled.

### Edge caching and purging

Public wikis set `$wgUseCdn = true` and `$wgCdnMaxAge = 18000` in `GlobalSettings.php`; private wikis never do. The same block sets `$wgResourceLoaderMaxage` to 30 days for versioned URLs and 18000 seconds for unversioned ones, so `/load.php` sends a matching `s-maxage`; versioned URLs are content-hashed and safe to hold longer. Cached responses only take effect when a Cloudflare Cache Rule serves HTML for the public hosts, because the default cache level does not store extension-less HTML regardless of `Cache-Control`.

`CFCachePurge` invalidates the edge on page save, deletion, and move through `DeferredUpdates`, using the same zone and token as the manual special page. Edits in the `MediaWiki:` namespace change interface messages and site CSS/JS, which every page of that wiki renders, so those purge the whole hostname with Cloudflare's `hosts` purge instead of a single URL. The purge is scoped to the wiki's canonical host, so editing `MediaWiki:Common.css` on one wiki never evicts cached pages from another wiki sharing the zone. It stays inert unless `$wgUseCdn` is true and `CFCachePurgeZoneId`/`CFCachePurgeApiToken` resolve, so no API calls occur without a CDN. Purge failures are logged to the `CFCachePurge` debug group and never surfaced to editors. The 18000 second TTL matches MediaWiki's default; because it is five hours, a missed purge leaves stale content until the entry expires, so verify purging after any change to the cache rule or credentials.

Rehearse restore, schema updates, cross-domain authentication, private uploads, wiki creation, jobs, dumps, search, and backup restoration before a write freeze. During cutover: stop writes/jobs, take a final coordinated snapshot, restore it, run explicit updates, validate, then switch traffic. Monitor HTTP errors, service health, job backlog, database connections, and free storage.

Rollback before accepting new writes: route traffic back to the original host or restore the exact previous image/configuration and coordinated database/files snapshot. After accepting writes, freeze again and reconcile data before rollback; simply running old code against migrated schemas is unsafe.

## Verification

`docker/tests/smoke.py` covers wiki API routing, missing wikis, sensitive paths, and counter increments. `docker/tests/check-images.sh` checks image exclusions and the counter user. Run the full counter test suite inside the Linux image by mounting `Moe-Counter/test` at `/app/test`. The new real-SQLite test requires a native module matching its runtime; the copied host `node_modules` may be incompatible and is never included in an image.

CI defines checkout completeness, immutable PHP syntax, Elastica, upstream CreateWiki/ManageWiki integration, full isolated catalogue/class-loading and skin asset checks, initialization twice, HTTP/browser and image checks, counter tests, and separate architecture builds. These configured gates still need to pass for the final candidate; workflow configuration is not executed evidence. Optional search testing is a manually selected job. The container shutdown check (`python3 docker/tests/counter-shutdown.py`) verifies that SIGTERM flushes a pending increment and that a replacement container can read it. The Playwright acceptance test (`npm ci`, then `npm run playwright:install && npm run test:browser`) checks browser login across all three local wikis, global logout, edits, Lua, uploads, thumbnails, newly created wikis, and anonymous private-file protection. Create fixtures first with `docker compose exec php php maintenance/run.php /opt/farm/test-fixtures.php --wiki=metawiki`. It scopes certificate bypass to the test browser; HTTP smoke tests independently validate the local CA. The job recovery check (`python3 docker/tests/jobs.py`) queues jobs on an existing and newly created wiki, restarts Redis, and verifies that the worker drains them. See [local verification results](VERIFICATION.md). For this new farm, rehearse fresh production initialization and backup/restore before public deployment. Migrating an existing farm additionally requires its actual backups and deployment inventory.

The candidate changes must be committed and pushed for the root GitHub workflow to run. MediaWiki, extensions, skins and bundled dependencies use ordinary tracked sources rather than unpublished embedded Git repositories. See [source preservation](VENDORED-SOURCES.md) and [clean-checkout/AMD64 evidence](UPGRADE-BUILD-VERIFICATION.md).

CI waits for all five local HTTPS hostnames with `python3 docker/tests/wait-https.py` before browser acceptance. Completely empty certificate storage can require an automatic issuance retry. The local SMTP acceptance check mounts `docker/tests/email.php` into the init container and verifies that MediaWiki's message appears in Mailpit; it refuses production or a different SMTP transport. `scripts/farm stop` stops every profile, including Mailpit and optional search.

Implementation references: [Caddy PHP routing](https://caddyserver.com/docs/caddyfile/directives/php_fastcgi), [Caddy local TLS](https://caddyserver.com/docs/caddyfile/directives/tls).

## Docker host storage failure

If Docker reports `read-only file system` or an extraction I/O error, check both the system drive and Docker's disk-image capacity. Source files on an external disk do not move Docker's image storage there. Free system-drive space or move the disk image using Docker Desktop settings, then restart Docker before retrying builds. Never reset Docker or delete volumes to repair this without a separate backup.

### Explicit live production editing

The production operator can opt in to `MW_CODE_MODE=bind`,
`MW_BIND_STRATEGY=live`, `MW_SOURCE_DIRECTORY=/var/www`. This uses the actual
checkout instead of exporting a versioned release. PHP and worker containers
mount source read-only; the authenticated editor alone mounts it writable.
Uploads, localization, and farm caches remain in their original named volumes.
The PHP HTTP runtime checks file timestamps on every request.

The reviewed server operator overlays live in `/var/lib/cloudwiki/editor` and
are explicitly included in production `COMPOSE_FILE`, so the original checkout's
Compose commands and newer deployment tools use the same source. Installation
uses `scripts/install-live-editor.py` on the production host: it checks the config
guard and clean source, takes a coordinated recovery snapshot, validates Caddy,
starts the editor and source mounts, verifies both password login and wiki API
health, and acknowledges these requested config changes. No application release
or database migration is performed during this switch.

`https://code.cloudwiki.us` uses code-server password authentication over HTTPS.
Retrieve the generated password over SSH:

```sh
sudo cat /var/lib/cloudwiki/editor/password
```

The official editor image is pinned by digest. It runs as UID 10001 with all
capabilities dropped, privilege escalation disabled, a read-only container root,
a separate network, a 1 GiB memory limit, and 0.75 CPU limit. Only the MediaWiki
source, editor home, its own auth configuration, and a fixed reload request
channel are mounted. It has no Docker socket, sudo privileges, production secret
mounts, parent Git metadata, or access to the rest of `/var/www`. The runtime
`PrivateSettings.php` loader is mounted read-only over the editor's placeholder.
As with all live PHP editing, saved code runs with the wiki application's
permissions when requested by visitors.

In the editor terminal, run `reload-code` after changes that require restarting
PHP or long-running workers. This creates a request; a root systemd path/service
executes only a fixed restart of PHP and queue/scheduler services, under the
production deployment lock. It ignores request contents and rejects symlinks.
Read `/run/cloudwiki-control/status.json` for the result. The editor cannot use
this channel to execute arbitrary host commands or restart other services.

Saved changes affect visitors immediately. Automatic deployments refuse tracked
changes and untracked MediaWiki files. They stop the editor and recheck source
before taking a snapshot or changing Git HEAD, keep it stopped through migrations
and health checks, then resume it after success. File ACLs are refreshed when Git
replaces source inodes. An interrupted migration keeps writers and the editor
stopped for deliberate recovery. Config changes still require explicit local
acknowledgement; the editor cannot acknowledge its own config changes.

Commit/review/push from the host over SSH or transfer the edits to your normal
Git checkout; parent `.git` metadata and GitHub credentials are intentionally
outside the browser editor. `diff.cloudwiki.us` reports live edits and
blocked-deployment status, with public inline text diffs for tracked source files.

### Wildcard production HTTPS and missing wikis

The wildcard operator overlay in `docker/wildcard` serves `*.cloudwiki.us` through
the wiki handler with a publicly trusted wildcard certificate. Unknown wiki names
reach MediaWiki's missing-wiki page and return HTTP 404. Exact `code`, `diff`, and
`counter` hosts keep their dedicated handlers. Cloudflare SSL verification remains
enabled; this does not enable per-request certificate issuance.

The server uses the pinned official `certbot/dns-cloudflare` image for DNS-01
validation. Its scoped DNS API token lives in the root-only file
`/var/lib/cloudwiki/wildcard/credentials/cloudflare.ini`, formatted as
`dns_cloudflare_api_token = TOKEN`. It is mounted only into the temporary
certificate client. An explicitly enabled certificate-tools profile makes the credential visible to
the config guard without attaching it to PHP, the editor, or Caddy.

`sudo python3 scripts/wildcard-tls.py issue` obtains the wildcard certificate.
`sudo python3 scripts/wildcard-tls.py install` validates its CA chain, hostname,
expiry, and private key, installs the proxy-only overlay, verifies missing-wiki
404s and the existing services, then enables automatic renewal. Live wiki source
is untouched. Only the requested proxy files are accepted into the config
baseline; unrelated, unaccepted live settings remain protected and reported.

`cloudwiki-wildcard-renew.timer` runs twice daily with a randomized delay. Renewal
runs without stopping the wiki. When the certificate changes, the helper exports
only its full chain and private key to Caddy's read-only TLS directory, validates
Caddy, and restarts only the web proxy under the deployment lock. Unaccepted
proxy or credential changes prevent activation. Certificate contents are validated
by the renewal helper rather than hashed into the config baseline, so routine
renewals do not create config drift.

```sh
sudo systemctl status cloudwiki-wildcard-renew.timer
sudo journalctl -u cloudwiki-wildcard-renew.service -n 30
sudo python3 /usr/local/libexec/cloudwiki-wildcard-tls.py renew --dry-run
```

### Retired steward role

The farm no longer defines or seeds `steward`. CentralAuth and GlobalBlocking's
bundled default grants for that group are removed as a farm policy patch; their
available rights and all other groups remain unchanged. The retired name stays
reserved in ManageWiki's disallowed groups to prevent recreation through its UI.
Historical rights logs and former-group records remain intact.

For an existing farm, audit with the explicit maintenance script before removal:

```sh
scripts/farm --env-file .env.production compose run --rm --no-deps --user www-data init php maintenance/run.php /opt/farm/retire-steward.php --wiki=metawiki
# After taking a recovery snapshot, repeat with --apply to remove memberships
# and any saved local/default/global steward definitions and refresh role caches.
```

The migration removes only the named role and uses MediaWiki/ManageWiki/CentralAuth
services so affected user and group caches are invalidated. It does not promote
anyone into another group. Core seed-administrator groups and existing staff
memberships retain their current permissions.

### Build and deployment progress on the changes dashboard

The changes dashboard ties CI to the latest `main` SHA and the Docker workflow,
including rerun attempts. It refreshes job/step status every minute independently
of the five-minute source comparison cache. The browser fetches reports every
30 seconds and updates elapsed timers every five seconds. GitHub check freshness,
runner heartbeat freshness, and the last build output time are shown separately.

`scripts/ci-build-progress.py` streams Docker build output to the existing Actions
log and reports timing metadata through a separate GitHub check every 30 seconds.
It publishes no log content or credentials, preserves the build's exit status,
and cannot turn a failed build into success if reporting fails. Only trusted
pushes and manual runs on `main` publish heartbeats. Existing runs without the wrapper show an
explicit message that heartbeat information is unavailable.

For minute polling, configure a root-only GitHub token in
`/var/lib/cloudwiki/diff/github-token` with repository Actions and Checks read
access. The dashboard uses it only for GitHub API reads. Unauthenticated CI polling
backs off to ten minutes to respect GitHub's lower public API limit; failed requests retain old data
with a stale warning rather than claiming current progress.

Timing warnings use a median from up to five successful workflow runs and require
at least three matching samples. A long step or quiet log alone is not classified
as stuck. Advisory catalogue failures are distinct from required failures.

The restricted production deployer writes fixed stage names, timestamps, a
15-second process heartbeat, and allowlisted blocking reasons to a private state
file. The report generator keeps publishing CI and deployment progress while the
deployment lock is held, retaining the last consistent release/config snapshot.
No deployment commands, registry tokens, or exception contents are published.

### Production architecture checks

The Docker stack workflow requires integration tests and native AMD64 architecture
checks before deployment. ARM64 compatibility is an independent, manual workflow:
open **Actions → ARM64 compatibility → Run workflow**. It uses QEMU emulation and
has a 90-minute timeout; its result does not block production deployment. AMD64
runtime checks reuse the images built by CI and have no QEMU setup step. Dependency/base-image
updates should still be checked on both architectures using the manual workflow.

### Browser fixture permissions

The development browser fixture explicitly grants its seed administrator the
`docker-browser-fixture` group on the central wiki. This group contains only
`createwiki`, is stored in that development farm's ManageWiki data, and is created
only by `test-fixtures.php`. The fixture refuses production and non-central wiki
execution. CI verifies the grant in a fresh PHP process before browser tests;
production initialization and administrator groups are unchanged.

### CI selection, caches, and parallel checks

`Docker stack` cancels superseded CI runs per branch/PR. Production deployment is
handled by the separate `Production deployment` workflow, whose production
concurrency group never cancels an active deployment.

The selector compares main with the public live release SHA, including pending
runtime changes from cancelled runs. Missing production data or ancestry selects
the full suite. Manual dispatch also selects the full suite. Docs-only edits skip
Docker and tests; dashboard-only edits run fast checks and publish an independent
asset release. Counter-only edits build the images but omit the unrelated wiki
suites. Unknown paths and runtime inputs such as dependency manifests select the
full suite.

PHP and web are built in order on one builder so web reuses PHP's stages; Counter
builds on another runner in parallel. BuildKit's persistent GitHub cache v2 stores
all intermediate layers, with separate farm/counter and AMD64/ARM64 scopes.
Trusted main builds push temporary `ci-COMMIT` image tags and share immutable
digests with test jobs. Pull requests share Docker image artifacts instead and do
not push packages. No test job rebuilds the images.

Native runtime/lint/source isolation, Counter, browser/restore, queues, upstream,
catalogue, and fresh-production checks run on separate runners with isolated farm
data. Browser tests and restore remain sequential because restore verifies their
uploads and page content. Queue tests remain sequential within their runner.
Catalogue setup/cleanup stays required; catalogue findings remain advisory.
NPM and Chromium downloads are cached on browser runners.

Only after every selected required job passes does CI emit a release manifest.
The deployment workflow accepts artifacts only from successful main push runs of
`Docker stack`, validates the source SHA, and uses the existing root-side image,
configuration, worktree, snapshot, and health guards. An untested CI image is never
selected for production. The optional manual search job also uses shared images.

Dashboard-only releases use the restricted `deploy-dashboard` SSH command. It
exports only the three fixed public assets and report generator, checks the
accepted config baseline, backs up the old assets, and leaves the application
checkout, databases, runtime images and secrets unchanged. The forced SSH wrapper
and its sudo rule must allow only this exact additional helper command:
`/usr/bin/python3 /usr/local/libexec/cloudwiki-deploy-dashboard.py`.
