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

To fill spare Cloudflare capacity with AbuseIPDB, store its key in
`/etc/cloudwiki/secrets/abuseipdb-key` (root, mode 0600) and set
`"abuseipdb": true` in edge.json. Each refresh reserves space for other
account lists and Spamhaus first, then adds individual public addresses
scored exactly 100 in feed order, skipping duplicates and covered addresses.
The local Anubis policy remains Spamhaus-only. A feed error stops the refresh
before replacement. Set the flag to false and refresh to restore DROP alone.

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

Except for exempt crawlers, GET and HEAD requests to RecentChanges and
RecentChangesLinked (including target subpages and filtered URLs) require
a verified login grant or the same difficulty-2 Anubis clearance on that host.
The challenge returns HTTP 418 without a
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
Verified meta-webindexer traffic is exempt only from the hourly challenge.
RecentChanges still challenges it, including on filtered URLs. Public robots.txt
groups it with Claude-SearchBot to discourage crawling Special pages.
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

## Abandoned challenges

The pressure service uses the rate Redis instance and requires Python
`redis.asyncio`. Deploy pressure.py with the matching pressure*.caddy files
and rate.caddy. Restart cloudwiki-pressure before reloading Caddy.

On non-DROP routes, Anubis challenge responses from the login, browser,
RecentChanges, hourly and pressure checks record an issuance. Parallel tabs
and retries share a five-minute grace period across hosts per canonical IP.
Anubis redirects issuing a clearance cookie reset the history. Redis stores
only timestamps under an IP digest for one hour. The pressure service's
loopback /status reports event totals before deduplication and error counts.

Three unsolved issuances at least five minutes old in the trailing hour
require the RecentChanges difficulty-2 challenge on subsequent PHP page
GETs and HEADs until completion or expiry. Its signed-in exemptions, trusted
crawler policy and one-hour host clearance apply. The extra gate skips shared
auth, authentication callbacks, submissions, API, REST and assets. The
independent DROP policy still takes precedence. Redis failures skip escalation.

## Login challenges

The native host needs python3-aiohttp, python3-redis and a loopback caching resolver
(systemd-resolved). For an existing rate installation, run
`sudo bash install-login.sh` from this directory, run `sudo bash install-pressure.sh` before installing rate.caddy
in /var/lib/cloudwiki-drop and reload cloudwiki-caddy. Restore the previous
rate.caddy and reload before disabling cloudwiki-login-{dronebl,anubis,browser}.

Local Special:CreateAccount GET and HEAD requests use the same login checks
and host-only clearance cookies before MediaWiki redirects to Special:UserLogin.
Account creation POSTs and both shared authentication hosts are excluded from
this additional check. The existing login rules still apply on those hosts.

On Special:UserLogin and Special:Login, including prefixed shared-auth paths,
Caddy sends only the canonical client IP to the loopback checker.
The checker queries dnsbl.dronebl.org and all.s5h.net concurrently, disclosing
the reversed IP to both DNS operators. System DNS caches replies by TTL.
DroneBL classes 3, 6–11 and 13–17 or an S5H reply of 127.0.0.2
trigger one difficulty-2 challenge (HTTP 403, private, no-store).
Errors, overload and the 600 ms timeout skip only the affected provider.
The cloudwiki-login-dronebl journal records provider availability warnings
and hourly S5H-only request counts without IPs. DROP takes precedence.

Listed clients receive one hour of clearance on the same host and IP.
For anonymous GET and HEAD requests on the initial wiki, unlisted visitors
receive a 307 to `/.within.website/cw-cookie/verify` with a random ticket.
The pressure service holds up to 2,048 original local URLs in memory for
120 seconds. Only a valid probe and ticket on the same host and client IP
can complete the round trip. A missing cookie, invalid ticket or IP change
at verification returns 403 without redirecting. A successful check issues
a 302 back to the original path and query with a 24-hour clearance.
Both cookie phases use `__Host-cw-browser` (Secure, HttpOnly, SameSite=Lax)
signed for the exact canonical IP, hostname, phase and expiry. The signing
key and pending tickets expire on service restart. A subsequent IP change
requires a fresh check. The cookie proves cookie support only.

Verified login grants and both shared auth hosts skip the 307. Existing
POST handling stays separate, including the cookie-less login 418 page.
The listed-IP challenge still applies on both auth hosts. A successful
cookie check removes only its own pending issuance. It cannot clear other
abandonments or satisfy a proof-of-work requirement. The loopback pressure
status endpoint reports aggregate counts under `cookie_checks`.
Where challenged, login POSTs require clearance. If it has expired the visitor
must submit the form again after completing the challenge. Credentials
are never replayed by the challenge. API endpoints, CentralLogin callbacks,
account creation submissions and password resets are outside the login POST
rule. The gate never reads form bodies.

## Wiki page cookie checks

On cache-eligible requests the Rust renderer runs first. Only its 404
fallback enters the wiki handler. Other page requests enter that handler
directly. The gate covers anonymous GET and HEAD requests to the wiki front
controller, including short URLs, PATH_INFO and query titles. Ordinary article
and main-page reads receive no additional check. API, REST, assets, shared
auth and authentication callbacks are excluded from the 307.

Special, MediaWiki, User and User talk pages share the login browser cookie,
as do history, diff, oldid, edit forms and mobile view switches. Verified
crawler ranges and user agents from the RecentChanges policy bypass the new
categories. RecentChanges, RecentChangesLinked and listed login or signup
reads retain their difficulty-2 checks. Independent DROP, abandonment,
hourly and pressure policies still apply.

Install with `sudo bash install-pressure.sh` before publishing rate.caddy.
cloudwiki-page-policy.timer refreshes the language and namespace snapshot
every 15 minutes. The pressure service checks for updates every 30 seconds.
Run `sudo systemctl start cloudwiki-page-policy.service` to refresh early.
Unknown hosts use canonical English names. Classification uses local files
and requires no PHP or database lookup per request. The loopback test in
`test-rate.sh` exercises a renderer hit and miss for the same title.

## Farm-wide PHP pressure

Run `bash test-pressure.sh` unprivileged on the native host. For an existing
rate installation run `sudo bash install-pressure.sh`, install rate.caddy
in /var/lib/cloudwiki-drop and reload cloudwiki-caddy. Remove the final
pressure.caddy import and reload before disabling the pressure services.

Check `curl -fsS http://127.0.0.1:8940/status`. One process tracks the newest
1,201 arrival times over 60 seconds across wiki hosts. Restarting clears it.
This measures demand on PHP routes after the earlier gates, including retries,
not completed PHP work. DROP traffic follows its separate policy. Static files
and Anubis resources do not count. Keep the matcher aligned with wiki.caddy.

Anonymous page GET/HEAD requests get fast challenges (HTTP 429, Retry-After
60) at depths 1, 2 and 3 starting with requests 601, 901 and 1,201 respectively.
The wiki socket queue above 10 for five seconds sets a minimum of 2 until it
recovers. Missing queue samples leave the request thresholds active. The
counter connection fallback preserves reads. Each tier has an independent
ten-minute host cookie. Active signed login grants bypass these challenges.
API, asset and shared authentication routes are counted without a pressure
challenge. Existing DROP, login, RecentChanges and hourly checks run first.
