# Native wiki DROP filter

Run `sudo bash deploy/native/drop/install.sh` on the native host. Verify the
wiki snippet and three new unit hashes against the deployment baseline before
accepting those paths. Only the shared wiki route is filtered. Registry lookups
and non-wiki services keep their existing routing.

Caddy selects candidate client IPs using the trusted proxy configuration.
Only these requests go to the loopback Anubis authorization service. Anubis
serves listed clients an HTTP 401 proof-of-work page (fast, difficulty 4).
The non-success status keeps Caddy from admitting an unsolved request.
The browser needs JavaScript and cookies. After verification it returns to
the wiki URL with a host-only cookie bound to the client IP. Direct API clients
and non-browser bots on listed networks cannot automatically complete this flow.
A challenge cannot replay an interrupted POST. No other bot policies are imported.
The cookie names in the systemd unit and generated filter must stay in sync.
The twice-daily systemd timer fetches both [Spamhaus DROP feeds](https://www.spamhaus.org/drop/),
copyright The Spamhaus Project SLU, subject to [their terms](https://www.spamhaus.org/drop/terms/).
Inspect `journalctl -u cloudwiki-drop-refresh` for failures. Fetch and validation
failures leave the previous snapshot in use. When a structurally valid feed is at least
seven days old, the job logs a warning and keeps the installed ranges for that
IP family so the other family can still update. This requires a valid existing
policy. A warning with `changed=True` means upstream changes were withheld.
During an Anubis restart listed
clients may briefly receive a gateway error.

To disable, stop the timer, remove the check.caddy import from the native
wiki snippet, reload cloudwiki-caddy, then disable and stop cloudwiki-anubis.
Move /var/lib/cloudwiki-drop outside its configured path so native installation
does not restore the import. Reconcile the changed baseline paths.

## Cloudflare for nozomi.wiki

The native timer runs at 00:00 and 12:00 UTC with a fixed host offset of up to 15 minutes.
Store an account Rule Lists Write credential restricted to the production
egress IP in /etc/cloudwiki/secrets/cloudwiki-drop-token (root, mode 0600).
Create the account IP list spamhaus_drop. In /var/lib/cloudwiki-drop/edge.json
set {"account":"<account id>","list":"<list id>","enabled":false}.
Start cloudwiki-drop-refresh.service and verify the list. Enable the zone WAF
Managed Challenge rule (ip.src in $spamhaus_drop), then set enabled to true
and run the service again. Only trusted edge peers on nozomi.wiki hosts with
CF-Connecting-IP skip Anubis. Do not disable the zone rule until restoring
origin checks by removing edge.json and rerunning the refresh.

Each refresh compares all pages of the remote list with the validated networks.
It replaces the list only on differences and checks asynchronous completion
and contents. A sync error fails the unit before publishing new local files.
Inspect both Cloudflare and the service journal after a failed operation since
an accepted asynchronous change may complete after a timeout. The token cannot
monitor zone rule status. Keep the rule active while the exemption is enabled.

## Rolling page limit

Build the Rust counter with `cargo build --release --locked --manifest-path deploy/native/drop/counter/Cargo.toml`.
Run `bash deploy/native/drop/test-rate.sh` on a Linux host with Caddy, Anubis,
Redis, PHP Redis and Python Redis installed. Then run
`sudo bash deploy/native/drop/install-rate.sh` on an existing native DROP
installation. Both scripts take an optional path to a prebuilt Linux binary.
Record the verified rate units and signing key in the native baseline.
The refresh generator includes rate.caddy when present. To disable, move
rate.caddy outside /var/lib/cloudwiki-drop and start cloudwiki-drop-refresh.
Verify the live routes before stopping any rate services.

Caddy counts requests reaching the shared wiki handler for /, /wiki/*,
and index.php (including rewritten /w/ pages and Special pages). It excludes
shared auth hosts, API, REST, ResourceLoader, media, static files and probes.
Edge cache hits never reach this handler. DROP clients keep their existing
challenge instead. Neither client headers nor cookies choose the counter key.

The counter uses one hashed canonical IP across hosts. The newest 1,001
timestamps are sufficient for an exact trailing hour. The separate local
Redis instance expires idle keys after an hour. Its 48 MiB LRU cap can evict
counters under pressure and restarting it clears counters. Redis errors allow
traffic and are logged. Counter connection failures fall back to the DROP
checker. Check cloudwiki-rate-{redis,counter,anubis} and their journals.

Only GET and HEAD can trigger the hourly challenge. POST and other methods
still count on eligible paths and pass through even when over limit.
The hourly challenge responds with HTTP 429 and a non-cacheable HTML page.
Caddy adds Retry-After only to that challenge. The delay is rounded up to whole
seconds until at most 999 earlier events remain, leaving room for the retry.
Further requests from the same IP can extend the wait. Completing the challenge
grants immediate clearance without waiting. The separate DROP challenge stays 401.

Over-limit requests use a separate Anubis cookie (difficulty 4, one hour,
host-only, IP-bound). The counter continues during clearance. Changing hosts
may require a fresh challenge.
Restarting rate Anubis invalidates existing clearances.

## Disabled page challenges

UserLogin and RecentChanges challenges are disabled. The deployed rate.caddy
does not import page-challenges.caddy, so these pages skip reputation lookups
and page-specific Anubis checks. The hourly and Spamhaus DROP rules still apply.
The following describes the optional configuration tested by test-rate.sh.

When enabled, the RecentChanges and UserLogin checks run only when the original URL
has a named query parameter (including a flag or empty value) or at least one
cookie has a nonempty value. Requests with neither skip these page checks,
including login reputation lookups. DROP and hourly counting are independent.

For eligible RecentChanges reads, verified crawlers pass directly.
Other visitors need a verified login grant or difficulty-2
Anubis clearance. The RecentChanges challenge returns HTTP 418 without a
Retry-After header. MediaWiki issues the host-only `__Host-cw-verified` cookie
on named login and authenticated page views. It expires after five minutes.
The Rust service verifies the host-bound HMAC and an active session marker
in rate Redis. Logout revokes the marker. Missing or evicted markers require
Anubis clearance. The grant has no effect on wiki permissions.

The installer creates a 32-byte key at `/etc/cloudwiki/secrets/recent-key`
(root:www-data, 0640). Systemd supplies it to the counter via LoadCredential.
Restart the counter after rotating the key. A dedicated Anubis
service issues and verifies these challenges under a separate URL and cookie
prefix. Crawler exemptions do not apply to login challenges.

## Verified crawlers

Run `sudo bash deploy/native/drop/install-crawlers.sh` after installing the rate
services. The timer rebuilds the hourly and RecentChanges policies at 00:30 and 12:30 UTC.
Every exemption requires both the crawler token and a matching network. The
counter continues to measure requests. No exemption applies to Spamhaus.
The provider feeds and current Meta AS32934 announcements are in crawlers.py.
Internet Archive and Wikimedia use the pinned Anubis ranges, which should
be reviewed on upgrades. User-agent matching cannot distinguish different
downstream uses of data collected by the same verified crawler.

On feed errors both previous policies stay installed. Check
`journalctl -u cloudwiki-crawlers`. Only the Anubis instances whose policies
change restart and invalidate their ephemeral clearances. Failed probes restore
all policies changed in that run. To revert, disable and stop the timer,
restore rate.yaml and recent-changes.yaml from the corresponding -base.yaml
files and restart cloudwiki-rate-anubis and cloudwiki-rate-recent-changes.

## Optional login challenges

The native host needs python3-aiohttp and a loopback caching resolver
(systemd-resolved). For an existing rate installation, run
`sudo bash install-login.sh` from this directory, then install rate.caddy
in /var/lib/cloudwiki-drop and reload cloudwiki-caddy. Restore the previous
rate.caddy and reload before disabling cloudwiki-login-{dronebl,anubis,browser}.

On eligible Special:UserLogin and Special:Login requests, including prefixed shared-auth paths,
Caddy sends only the canonical client IP to the loopback checker.
The checker queries dnsbl.dronebl.org and all.s5h.net concurrently, disclosing
the reversed IP to both DNS operators. System DNS caches replies by TTL.
DroneBL classes 3, 8, 9, 10, 11, 14 and 17 or an S5H reply of 127.0.0.2
trigger one difficulty-2 challenge (HTTP 403, private, no-store).
Errors, overload and the 600 ms timeout skip only the affected provider.
The cloudwiki-login-dronebl journal records provider availability warnings
and hourly S5H-only request counts without IPs. DROP takes precedence.

Listed clients receive one hour of clearance on the same host and IP.
Unlisted visitors get a difficulty-1 metarefresh
challenge (HTTP 418, private, no-store) on the initial wiki before CentralAuth.
Only the browser clearance cookie is forwarded to this Anubis check.
Each wiki issues a 24-hour cookie. Neither auth.nozomi.wiki nor
auth.cloudwiki.us requires this cookie, including direct login and POST
requests. The listed-IP challenge still applies on both auth hosts.
Anubis uses the original URL including its query for the return trip.
The browser cookie cannot satisfy the listed-IP challenge.
Where challenged, login POSTs require clearance. If it has expired the visitor
must submit the form again after completing the challenge. Credentials
are never replayed by the challenge. API endpoints, CentralLogin callbacks,
account creation and password resets are outside this rule. Matching is by
URL and does not cover translated special-page names or titles in POST bodies.
