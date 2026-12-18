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
failures leave the previous snapshot in use. During an Anubis restart listed
clients may briefly receive a gateway error.

To disable, stop the timer, remove the check.caddy import from the native
wiki snippet, reload cloudwiki-caddy, then disable and stop cloudwiki-anubis.
Move /var/lib/cloudwiki-drop outside its configured path so native installation
does not restore the import. Reconcile the changed baseline paths.
