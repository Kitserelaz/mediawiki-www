package web

import (
	"context"
	"encoding/json"
	"fmt"
	"html"
	"io"
	"net"
	"os"
	"strings"
	"sync"
	"time"

	"github.com/a-h/templ"
	"github.com/google/uuid"

	"github.com/TecharoHQ/anubis"
	"github.com/TecharoHQ/anubis/lib/challenge"
	"github.com/TecharoHQ/anubis/lib/config"
	"github.com/TecharoHQ/anubis/lib/localization"
)

const (
	vector22HostsFile = "/var/lib/cloudwiki-drop/vector22-hosts.txt"
	wikiCSSDir        = "/var/lib/cloudwiki-drop/wiki-css"
	maxWikiCSSBytes   = 65536
)

type cachedCSS struct {
	css       string
	mtime     time.Time
	lastCheck time.Time
}

var (
	v22Mu        sync.RWMutex
	v22Hosts     map[string]struct{}
	v22Mtime     time.Time
	v22LastCheck time.Time

	wikiCSSMu    sync.RWMutex
	wikiCSSCache = make(map[string]cachedCSS)
)

func cleanHost(rawHost string) string {
	host := strings.ToLower(strings.TrimSpace(rawHost))
	if h, _, err := net.SplitHostPort(host); err == nil {
		host = h
	}
	return host
}

func validCSSHost(host string) bool {
	if host == "" || len(host) > 253 || strings.Contains(host, "..") || strings.ContainsAny(host, `/\`) {
		return false
	}
	for _, r := range host {
		if !((r >= 'a' && r <= 'z') || (r >= '0' && r <= '9') || r == '-' || r == '.') {
			return false
		}
	}
	return true
}

func loadWikiCSS(rawHost string) string {
	host := cleanHost(rawHost)
	if !validCSSHost(host) {
		return ""
	}
	now := time.Now()
	wikiCSSMu.RLock()
	entry, ok := wikiCSSCache[host]
	wikiCSSMu.RUnlock()
	if ok && now.Sub(entry.lastCheck) <= 5*time.Second {
		return entry.css
	}
	wikiCSSMu.Lock()
	defer wikiCSSMu.Unlock()
	entry = wikiCSSCache[host]
	if !entry.lastCheck.IsZero() && now.Sub(entry.lastCheck) <= 5*time.Second {
		return entry.css
	}
	entry.lastCheck = now
	path := wikiCSSDir + "/" + host + ".css"
	if st, err := os.Stat(path); err == nil && !st.IsDir() && st.Size() > 0 && st.Size() <= maxWikiCSSBytes {
		if !st.ModTime().Equal(entry.mtime) {
			if raw, err := os.ReadFile(path); err == nil {
				// Prevent closing the <style> element from raw CSS.
				entry.css = strings.ReplaceAll(string(raw), "</style", "<\\/style")
				entry.css = strings.ReplaceAll(entry.css, "</STYLE", "<\\/STYLE")
				entry.mtime = st.ModTime()
			}
		}
	} else {
		entry.css = ""
		entry.mtime = time.Time{}
	}
	wikiCSSCache[host] = entry
	return entry.css
}

func IsVector22Host(rawHost string) bool {
	host := strings.ToLower(strings.TrimSpace(rawHost))
	if h, _, err := net.SplitHostPort(host); err == nil {
		host = h
	}
	if host == "" {
		return false
	}
	now := time.Now()
	v22Mu.RLock()
	needCheck := now.Sub(v22LastCheck) > 5*time.Second
	if !needCheck {
		_, ok := v22Hosts[host]
		v22Mu.RUnlock()
		return ok
	}
	v22Mu.RUnlock()

	v22Mu.Lock()
	defer v22Mu.Unlock()
	if now.Sub(v22LastCheck) > 5*time.Second {
		v22LastCheck = now
		if st, err := os.Stat(vector22HostsFile); err == nil {
			if !st.ModTime().Equal(v22Mtime) {
				if raw, err := os.ReadFile(vector22HostsFile); err == nil {
					next := make(map[string]struct{})
					for _, line := range strings.Split(string(raw), "\n") {
						h := strings.ToLower(strings.TrimSpace(line))
						if h != "" && !strings.HasPrefix(h, "#") {
							next[h] = struct{}{}
						}
					}
					v22Hosts = next
					v22Mtime = st.ModTime()
				}
			}
		} else {
			v22Hosts = nil
			v22Mtime = time.Time{}
		}
	}
	_, ok := v22Hosts[host]
	return ok
}

func writeJSONScript(w io.Writer, id string, val any) error {
	b, err := json.Marshal(val)
	if err != nil {
		return err
	}
	_, err = fmt.Fprintf(w, `<script id="%s" type="application/json">%s</script>`, html.EscapeString(id), string(b))
	return err
}

func Vector22BaseWithChallengeAndOGTags(
	host string,
	title string,
	body templ.Component,
	impressum *config.Impressum,
	honeypot *config.Honeypot,
	chall *challenge.Challenge,
	rules *config.ChallengeRules,
	ogTags map[string]string,
	localizer *localization.SimpleLocalizer,
) templ.Component {
	challengePayload := struct {
		Rules     *config.ChallengeRules `json:"rules"`
		Challenge any                    `json:"challenge"`
	}{
		Challenge: chall,
		Rules:     rules,
	}
	return templ.ComponentFunc(func(ctx context.Context, w io.Writer) error {
		lang := html.EscapeString(localizer.GetLang())
		escTitle := html.EscapeString(title)
		if _, err := fmt.Fprintf(w, `<!DOCTYPE html><html lang="%s" class="client-nojs vector-feature-limited-width-clientpref-1"><head><title>%s</title><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex,nofollow">`, lang, escTitle); err != nil {
			return err
		}
		for k, v := range ogTags {
			if _, err := fmt.Fprintf(w, `<meta property="%s" content="%s">`, html.EscapeString(k), html.EscapeString(v)); err != nil {
				return err
			}
		}
		if _, err := io.WriteString(w, vector22InlineCSS); err != nil {
			return err
		}
		if wikiCSS := loadWikiCSS(host); wikiCSS != "" {
			if _, err := fmt.Fprintf(w, `<style data-cw-wiki-css="1">%s</style><style>#progress{visibility:visible!important;opacity:1!important}#status{display:block!important;visibility:visible!important}#anubis-script-error{visibility:visible!important}</style>`, wikiCSS); err != nil {
				return err
			}
		}
		if err := writeJSONScript(w, "anubis_version", anubis.Version); err != nil {
			return err
		}
		if err := writeJSONScript(w, "anubis_challenge", challengePayload); err != nil {
			return err
		}
		if err := writeJSONScript(w, "anubis_base_prefix", anubis.BasePrefix); err != nil {
			return err
		}
		if err := writeJSONScript(w, "anubis_public_url", anubis.PublicUrl); err != nil {
			return err
		}
		if _, err := io.WriteString(w, `</head><body id="top" class="skin-vector skin-vector-search-vue mediawiki skin--responsive vector-sticky-header-disabled">`); err != nil {
			return err
		}
		if honeypot != nil && honeypot.Enabled {
			if err := honeypotLink(anubis.BasePrefix+fmt.Sprintf("%shoneypot/%s/init", anubis.APIPrefix, uuid.NewString())).Render(ctx, w); err != nil {
				return err
			}
		}
		if _, err := fmt.Fprintf(w, `<div class="mw-page-container"><div class="mw-page-container-inner"><div class="vector-header-container"><header class="vector-header mw-header"><div class="vector-header-start"></div><div class="vector-header-end"></div></header></div><div class="mw-content-container"><main id="content" class="mw-body"><header class="mw-body-header vector-page-titlebar"><h1 id="firstHeading" class="firstHeading mw-first-heading"><span id="title">%s</span></h1></header><div id="bodyContent" class="vector-body"><div id="mw-content-text" class="mw-body-content">`, escTitle); err != nil {
			return err
		}
		if err := body.Render(ctx, w); err != nil {
			return err
		}
		if _, err := fmt.Fprintf(w, `</div></div></main></div><div class="mw-footer-container"><footer id="footer" class="mw-footer"><ul id="footer-info"><li>%s <a href="https://github.com/TecharoHQ/anubis">Anubis</a> %s <a href="https://techaro.lol">Techaro</a>. %s.</li><li>%s <a href="https://bsky.app/profile/celphase.bsky.social">%s</a>.</li>`,
			html.EscapeString(localizer.T("protected_by")),
			html.EscapeString(localizer.T("protected_from")),
			html.EscapeString(localizer.T("made_with")),
			html.EscapeString(localizer.T("mascot_design")),
			html.EscapeString(localizer.T("celphase")),
		); err != nil {
			return err
		}
		if impressum != nil {
			if _, err := fmt.Fprintf(w, `<li>%s -- <a href="%s">Imprint</a></li>`,
				impressum.Footer,
				html.EscapeString(anubis.BasePrefix+fmt.Sprintf("%simprint", anubis.APIPrefix)),
			); err != nil {
				return err
			}
		}
		_, err := fmt.Fprintf(w, `<li>%s <code>%s</code>.</li></ul></footer></div></div></div></body></html>`,
			html.EscapeString(localizer.T("version_info")),
			html.EscapeString(anubis.Version),
		)
		return err
	})
}

const vector22InlineCSS = `<style>
:root{--background-color-base:#fff;--background-color-neutral-subtle:#f8f9fa;--background-color-neutral:#eaecf0;--color-base:#202122;--color-subtle:#54595d;--border-color-base:#a2a9b1;--border-color-subtle:#c8ccd1;--color-progressive:#3366cc;--color-progressive--hover:#2a4b8d}
@media (prefers-color-scheme:dark){:root{--background-color-base:#101418;--background-color-neutral-subtle:#202122;--background-color-neutral:#27292d;--color-base:#eaecf0;--color-subtle:#a2a9b1;--border-color-base:#54595d;--border-color-subtle:#3b4046;--color-progressive:#88a3e8;--color-progressive--hover:#a6bcf0}}
*,*::before,*::after{box-sizing:border-box}
html,body{margin:0;padding:0;background:var(--background-color-base);color:var(--color-base);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Lato,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.6}
.mw-page-container{position:relative;z-index:0;min-height:100vh;padding:0 1.5rem 2rem;background:var(--background-color-base)}
.mw-page-container-inner{max-width:60rem;margin:0 auto}
.vector-header-container{height:3.125rem;border-bottom:1px solid var(--border-color-subtle);margin-bottom:1.5rem}
.mw-body{max-width:44rem;margin:0 auto;padding:1.25rem 0 2rem}
.vector-page-titlebar{box-shadow:inset 0 -1px 0 0 var(--border-color-base);padding-bottom:.35rem;margin-bottom:1.25rem}
.mw-first-heading{margin:0;font-family:"Linux Libertine","Georgia","Times","Source Serif 4",serif;font-size:1.8em;font-weight:400;line-height:1.375;color:var(--color-base)}
.centered-div{text-align:left}
#image{display:block;max-width:200px;height:auto;margin:0 auto 1rem}
#status{margin:.5rem 0 1rem;font-weight:500;font-variant-numeric:tabular-nums}
#progress{display:none;width:100%;max-width:24rem;height:.625rem;margin:.75rem 0 1.25rem;border-radius:9999px;background:var(--background-color-neutral);border:1px solid var(--border-color-subtle);overflow:hidden}
.bar-inner{background:var(--color-progressive);height:100%;width:0;transition:width .25s ease-in}
details{margin-top:1rem;padding:.75rem 1rem;background:var(--background-color-neutral-subtle);border:1px solid var(--border-color-subtle);border-radius:2px;color:var(--color-subtle);font-size:.875rem}
details p{margin:.5rem 0 0}
a{color:var(--color-progressive);text-decoration:none}
a:hover,a:focus-visible{color:var(--color-progressive--hover);text-decoration:underline}
code{padding:.1em .35em;background:var(--background-color-neutral);border:1px solid var(--border-color-subtle);border-radius:2px;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:.85em}
.mw-footer-container{max-width:44rem;margin:0 auto;padding-top:1rem;border-top:1px solid var(--border-color-base)}
.mw-footer ul{list-style:none;margin:0;padding:0;font-size:.75rem;line-height:1.6;color:var(--color-subtle)}
.mw-footer li{margin:.25rem 0}
@media (max-width:600px){.mw-page-container{padding:0 1rem 1.5rem}.vector-header-container{height:2rem;margin-bottom:1rem}}
</style>`
