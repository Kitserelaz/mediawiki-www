# DomainAgeFilter

CloudWiki loads this extension globally. Set `$wgDomainAgeFilterEnabled = false` to
disable it or `$wgDomainAgeFilterLogOnly = true` to observe decisions without rejecting edits.
No database update is needed. No group receives `domainagefilter-bypass` by default.

On EditFilterMergedContent the filter compares parsed URL indexes with the page's
external links table, as AbuseFilter does. A changed path counts as a new URL.
The table can lag recent edits until link updates finish. The check covers edits
that run this hook, not arbitrary direct PageUpdater writes or redirect targets.
MediaWiki's email confirmation check uses CentralAuth for attached accounts.

The default minimum registration age is 365 elapsed UTC days. Zero disables
age lookups. IP literals and common shorteners have independent switches.
Platform roots and descendants are exempt. Custom domains must match the exact
host of an active claim and the current URL of a non-deleted wiki. No permanent
custom-domain allowlist is cached.

Only the ASCII registrable domain goes to the HTTPS registry. Redirects are
disabled. Positive and negative results share the cluster cache. An RDAP 404
with errorCode 404 is treated as unregistered. Missing dates, unsupported TLDs,
outages and registry rate limits fail open by default. The DomainAgeFilter log
channel records the domain and decision, without the URL path or user email.
The lookup budget is two seconds and eight uncached requests per edit. Edits
exceeding this budget can be retried using the cached results. The shared
outbound limit is 120 requests per minute. A private hosting subdomain inherits
the registration age of the provider's domain.

## Refresh registry data

The ICANN portion of the Public Suffix List in data/suffixes.txt is derived from
https://publicsuffix.org/list/public_suffix_list.dat (2026-12-17) and is subject
to the Mozilla Public License, v. 2.0, https://mozilla.org/MPL/2.0/.
The RDAP endpoint map is derived from the IANA DNS bootstrap (2026-12-02).
Refresh from this directory, review endpoint changes and commit both generated files.

```sh
tmp=$(mktemp -d)
curl -fsSL https://publicsuffix.org/list/public_suffix_list.dat -o "$tmp/psl"
curl -fsSL https://data.iana.org/rdap/dns.json -o "$tmp/dns.json"
php data/build.php "$tmp/psl" "$tmp/dns.json"
```

## Admin panel activity

Native production sets `$wgDomainAgeFilterJournal`. The cloudwiki-domain-age
journal identifier receives one record per filter evaluation with a decision
or a domain lookup. Verified, bypassed and exempt edits do not count. A block
reports its triggering domain. An allow reports the first unavailable date or
the youngest checked domain. The record omits IP literals, full URLs, page
titles and editor identifiers. Counts include cached checks and repeated edit
attempts. The admin agent reads only events from the PHP service.
