// Local-only Citizen assembly & full-page public HTML cache.
// No response headers, identities, or cookies in storage.
use std::{
    collections::{HashMap, VecDeque},
    fs,
    io::{self, Read, Write},
    net::{TcpListener, TcpStream},
    os::unix::{
        fs::PermissionsExt,
        net::{UnixListener, UnixStream},
    },
    path::{Path, PathBuf},
    sync::{Arc, Mutex},
    thread,
    time::{Duration, Instant, SystemTime, UNIX_EPOCH},
};

const LIMIT: usize = 2 << 20;
const RAM: usize = 16 << 20;
const DAY: Duration = Duration::from_secs(86400);
const PAGE_TTL: Duration = Duration::from_secs(900);
const HTTP_BIND: &str = "127.0.0.1:8931";
const REDIS_ADDR: &str = "127.0.0.1:16381";
const RECENT_KEY_PATH: &str = "/etc/cloudwiki/secrets/recent-key";
const MAX_HOST_LEN: usize = 253;
const MAX_URI_LEN: usize = 2048;

type Key = [u8; 32];
type Body = Arc<Vec<u8>>;

// Minimal pure-std SHA-256 + HMAC-SHA256 for verifying __Host-cw-verified cookies.
const SHA256_K: [u32; 64] = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
];

fn sha256(data: &[u8]) -> [u8; 32] {
    let mut h: [u32; 8] = [
        0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
        0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
    ];
    let mut msg = Vec::with_capacity(data.len() + 72);
    msg.extend_from_slice(data);
    msg.push(0x80);
    while (msg.len() + 8) % 64 != 0 {
        msg.push(0);
    }
    msg.extend_from_slice(&((data.len() as u64) * 8).to_be_bytes());
    for chunk in msg.chunks_exact(64) {
        let mut w = [0u32; 64];
        for i in 0..16 {
            w[i] = u32::from_be_bytes([
                chunk[i * 4],
                chunk[i * 4 + 1],
                chunk[i * 4 + 2],
                chunk[i * 4 + 3],
            ]);
        }
        for i in 16..64 {
            let s0 = w[i - 15].rotate_right(7) ^ w[i - 15].rotate_right(18) ^ (w[i - 15] >> 3);
            let s1 = w[i - 2].rotate_right(17) ^ w[i - 2].rotate_right(19) ^ (w[i - 2] >> 10);
            w[i] = w[i - 16].wrapping_add(s0).wrapping_add(w[i - 7]).wrapping_add(s1);
        }
        let [mut a, mut b, mut c, mut d, mut e, mut f, mut g, mut hh] = h;
        for i in 0..64 {
            let s1 = e.rotate_right(6) ^ e.rotate_right(11) ^ e.rotate_right(25);
            let ch = (e & f) ^ ((!e) & g);
            let t1 = hh.wrapping_add(s1).wrapping_add(ch).wrapping_add(SHA256_K[i]).wrapping_add(w[i]);
            let s0 = a.rotate_right(2) ^ a.rotate_right(13) ^ a.rotate_right(22);
            let maj = (a & b) ^ (a & c) ^ (b & c);
            let t2 = s0.wrapping_add(maj);
            hh = g;
            g = f;
            f = e;
            e = d.wrapping_add(t1);
            d = c;
            c = b;
            b = a;
            a = t1.wrapping_add(t2);
        }
        h[0] = h[0].wrapping_add(a);
        h[1] = h[1].wrapping_add(b);
        h[2] = h[2].wrapping_add(c);
        h[3] = h[3].wrapping_add(d);
        h[4] = h[4].wrapping_add(e);
        h[5] = h[5].wrapping_add(f);
        h[6] = h[6].wrapping_add(g);
        h[7] = h[7].wrapping_add(hh);
    }
    let mut out = [0u8; 32];
    for (i, word) in h.iter().enumerate() {
        out[i * 4..i * 4 + 4].copy_from_slice(&word.to_be_bytes());
    }
    out
}

fn hmac_sha256_hex(key: &[u8], msg: &[u8]) -> String {
    let mut block = [0u8; 64];
    if key.len() > 64 {
        let hashed = sha256(key);
        block[..32].copy_from_slice(&hashed);
    } else {
        block[..key.len()].copy_from_slice(key);
    }
    let mut ipad = [0x36u8; 64];
    let mut opad = [0x5cu8; 64];
    for i in 0..64 {
        ipad[i] ^= block[i];
        opad[i] ^= block[i];
    }
    let mut inner = Vec::with_capacity(64 + msg.len());
    inner.extend_from_slice(&ipad);
    inner.extend_from_slice(msg);
    let inner_hash = sha256(&inner);
    let mut outer = [0u8; 96];
    outer[..64].copy_from_slice(&opad);
    outer[64..].copy_from_slice(&inner_hash);
    hex_key(&sha256(&outer))
}

fn ct_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (&x, &y) in a.iter().zip(b.iter()) {
        diff |= x ^ y;
    }
    diff == 0
}

#[derive(Debug, Clone)]
struct RenderUser {
    id: u64,
    name: String,
    groups: Vec<String>,
    rights: Vec<String>,
    unread: u64,
    watched: Vec<String>,
}

fn parse_cookie_value<'a>(cookie_header: &'a str, target: &str) -> Option<&'a str> {
    for part in cookie_header.split(';') {
        let trimmed = part.trim();
        if let Some((k, v)) = trimmed.split_once('=') {
            if k.trim() == target {
                return Some(v.trim());
            }
        }
    }
    None
}

fn verify_recent_grant(cookie_val: &str, host: &str, key: &[u8], now_secs: u64) -> Option<String> {
    let mut parts = cookie_val.splitn(3, '.');
    let exp_str = parts.next()?;
    let id = parts.next()?;
    let sig = parts.next()?;
    if id.len() != 64 || !id.bytes().all(|b| b.is_ascii_hexdigit()) {
        return None;
    }
    let exp: u64 = exp_str.parse().ok()?;
    if exp <= now_secs {
        return None;
    }
    let expected = hmac_sha256_hex(key, format!("recent-v1\n{host}\n{exp_str}.{id}").as_bytes());
    ct_eq(sig.as_bytes(), expected.as_bytes()).then(|| id.to_string())
}

fn redis_get_pair(addr: &str, key1: &str, key2: &str) -> Option<(String, String)> {
    let mut s = TcpStream::connect_timeout(&addr.parse().ok()?, Duration::from_millis(100)).ok()?;
    s.set_read_timeout(Some(Duration::from_millis(150))).ok()?;
    s.set_write_timeout(Some(Duration::from_millis(100))).ok()?;
    let cmd = format!(
        "*3\r\n$4\r\nMGET\r\n${}\r\n{key1}\r\n${}\r\n{key2}\r\n",
        key1.len(),
        key2.len()
    );
    s.write_all(cmd.as_bytes()).ok()?;
    let mut buf = Vec::with_capacity(2048);
    let mut tmp = [0u8; 1024];
    loop {
        let n = s.read(&mut tmp).ok()?;
        if n == 0 {
            break;
        }
        buf.extend_from_slice(&tmp[..n]);
        if let Some(pair) = parse_resp_mget2(&buf) {
            return Some(pair);
        }
        if buf.len() > 16384 {
            return None;
        }
    }
    None
}

fn parse_resp_mget2(data: &[u8]) -> Option<(String, String)> {
    if !data.starts_with(b"*2\r\n") {
        return None;
    }
    let mut pos = 4usize;
    let mut out = Vec::with_capacity(2);
    for _ in 0..2 {
        if pos >= data.len() || data[pos] != b'$' {
            return None;
        }
        let end = data[pos..].windows(2).position(|w| w == b"\r\n")?;
        let len_str = std::str::from_utf8(&data[pos + 1..pos + end]).ok()?;
        let len: isize = len_str.parse().ok()?;
        if len < 0 {
            return None;
        }
        let start = pos + end + 2;
        let finish = start + (len as usize);
        if finish + 2 > data.len() {
            return None;
        }
        out.push(String::from_utf8(data[start..finish].to_vec()).ok()?);
        pos = finish + 2;
    }
    Some((out.remove(0), out.remove(0)))
}

fn extract_json_u64(json: &str, key: &str) -> Option<u64> {
    let needle = format!("\"{key}\":");
    let start = json.find(&needle)? + needle.len();
    let rest = json[start..].trim_start();
    let digits_len = rest.bytes().take_while(|b| b.is_ascii_digit()).count();
    (digits_len > 0).then(|| rest[..digits_len].parse().ok()).flatten()
}

fn extract_json_string(json: &str, key: &str) -> Option<String> {
    let needle = format!("\"{key}\":\"");
    let start = json.find(&needle)? + needle.len();
    let bytes = json.as_bytes();
    let mut i = start;
    let mut out = String::new();
    while i < bytes.len() {
        let b = bytes[i];
        if b == b'"' {
            return Some(out);
        }
        if b == b'\\' {
            i += 1;
            if i >= bytes.len() {
                return None;
            }
            match bytes[i] {
                b'"' => out.push('"'),
                b'\\' => out.push('\\'),
                b'/' => out.push('/'),
                _ => return None,
            }
            i += 1;
        } else {
            let ch = json[i..].chars().next()?;
            out.push(ch);
            i += ch.len_utf8();
        }
    }
    None
}

fn extract_json_string_array(json: &str, key: &str) -> Vec<String> {
    let needle = format!("\"{key}\":[");
    let Some(start) = json.find(&needle).map(|i| i + needle.len()) else {
        return Vec::new();
    };
    let Some(end) = json[start..].find(']') else {
        return Vec::new();
    };
    let slice = &json[start..start + end];
    let mut items = Vec::new();
    for item in slice.split(',') {
        let t = item.trim();
        if t.len() >= 2 && t.starts_with('"') && t.ends_with('"') {
            let inner = &t[1..t.len() - 1];
            if !inner.is_empty() && !inner.contains('\\') && !inner.contains('"') {
                items.push(inner.to_string());
            }
        }
    }
    items
}

fn parse_render_user(json: &str) -> Option<RenderUser> {
    if !json.contains("\"blocked\":false") || !json.contains("\"skin\":\"citizen\"") {
        return None;
    }
    let id = extract_json_u64(json, "id")?;
    if id == 0 {
        return None;
    }
    let name = extract_json_string(json, "u")?;
    if name.is_empty() {
        return None;
    }
    let groups = extract_json_string_array(json, "groups");
    if groups.is_empty() {
        return None;
    }
    let rights = extract_json_string_array(json, "rights");
    let unread = extract_json_u64(json, "unread").unwrap_or(0);
    let watched = extract_json_string_array(json, "watched");
    Some(RenderUser {
        id,
        name,
        groups,
        rights,
        unread,
        watched,
    })
}

fn html_escape(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for ch in s.chars() {
        match ch {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#39;"),
            _ => out.push(ch),
        }
    }
    out
}

fn json_escape(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for ch in s.chars() {
        match ch {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '<' => out.push_str("\\u003c"),
            '>' => out.push_str("\\u003e"),
            '&' => out.push_str("\\u0026"),
            c if (c as u32) < 0x20 => out.push_str(&format!("\\u{:04x}", c as u32)),
            c => out.push(c),
        }
    }
    out
}

fn mw_title_url(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for b in s.bytes() {
        match b {
            b' ' => out.push('_'),
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' | b':' | b'/' => {
                out.push(b as char)
            }
            _ => out.push_str(&format!("%{b:02X}")),
        }
    }
    out
}

fn personalize_citizen_html(html: &str, uri: &str, user: &RenderUser) -> Option<String> {
    let user_html = html_escape(&user.name);
    let user_json = json_escape(&user.name);
    let user_url = mw_title_url(&user.name);
    let groups_json = user
        .groups
        .iter()
        .map(|g| format!("\"{}\"", json_escape(g)))
        .collect::<Vec<_>>()
        .join(",");

    let wg_name_old = "\"wgUserName\":null";
    let wg_groups_old = "\"wgUserGroups\":[\"*\"]";
    if !html.contains(wg_name_old) || !html.contains(wg_groups_old) {
        return None;
    }

    let ui_start = html.find("<div class=\"citizen-userInfo\">")?;
    let ui_marker = "\t\t\t\t\t\t<nav\r\n\tid=\"p-user-interface-preferences\"";
    let ui_end = html[ui_start..].find(ui_marker)? + ui_start;

    let pp_start = html.find("<nav\r\n\tid=\"p-personal\"")?;
    let pp_end_rel = html[pp_start..].find("</nav>")?;
    let pp_end = pp_start + pp_end_rel + "</nav>".len();

    let new_ui = format!(
        "<div class=\"citizen-userInfo\">\n\t<div class=\"citizen-userInfo-title\">\n\t\t<div><a href=\"/w/User:{user_url}\">{user_html}</a></div>\n\t</div>\n</div>\n"
    );
    let new_pp = format!(
        "<nav id=\"p-personal\" class=\"citizen-menu mw-portlet mw-portlet-personal\" aria-label=\"Personal tools\" title=\"User menu\">\n\t<div class=\"citizen-menu__heading\">Personal tools</div>\n\t<div class=\"citizen-menu__content\"><ul class=\"citizen-menu__content-list\">\n\t\t<li id=\"pt-userpage\" class=\"mw-list-item\"><a href=\"/w/User:{user_url}\"><span>{user_html}</span></a></li>\n\t\t<li id=\"pt-mytalk\" class=\"mw-list-item\"><a href=\"/w/User_talk:{user_url}\"><span>Talk</span></a></li>\n\t\t<li id=\"pt-preferences\" class=\"mw-list-item\"><a href=\"/w/Special:Preferences\"><span>Preferences</span></a></li>\n\t\t<li id=\"pt-watchlist\" class=\"mw-list-item\"><a href=\"/w/Special:Watchlist\"><span>Watchlist</span></a></li>\n\t\t<li id=\"pt-mycontris\" class=\"mw-list-item\"><a href=\"/w/Special:Contributions/{user_url}\"><span>Contributions</span></a></li>\n\t\t<li id=\"pt-logout\" class=\"mw-list-item\"><a href=\"/w/Special:UserLogout\"><span>Log out</span></a></li>\n\t</ul></div></nav>"
    );

    let mut out = String::with_capacity(html.len() + 1024);
    out.push_str(&html[..ui_start]);
    out.push_str(&new_ui);
    out.push_str(&html[ui_end..pp_start]);
    out.push_str(&new_pp);
    out.push_str(&html[pp_end..]);

    let out = out.replacen(
        wg_name_old,
        &format!("\"wgUserName\":\"{user_json}\",\"wgUserId\":{}", user.id),
        1,
    );
    let mut out = out.replacen(wg_groups_old, &format!("\"wgUserGroups\":[{groups_json}]"), 1);

    // 1. Echo notification badge right before citizen-userMenu.
    let user_menu_anchor = "<div class=\"citizen-userMenu citizen-header__item citizen-dropdown\">";
    if let Some(pos) = out.find(user_menu_anchor) {
        let badge = if user.unread > 99 {
            "99+".to_string()
        } else {
            user.unread.to_string()
        };
        let badge_attr = if user.unread > 0 {
            format!(" data-counter-num=\"{}\" data-counter-text=\"{badge}\"", user.unread)
        } else {
            String::new()
        };
        let badge_html = if user.unread > 0 {
            format!(" <span class=\"mw-echo-notifications-badge-text\">{badge}</span>")
        } else {
            String::new()
        };
        let echo_html = format!(
            "<div id=\"pt-notifications-alert\" class=\"citizen-header__item cw-render-echo\"><a href=\"/w/Special:Notifications\" class=\"citizen-cdx-button--size-large cdx-button cdx-button--fake-button cdx-button--fake-button--enabled cdx-button--weight-quiet cdx-button--icon-only\" title=\"Notifications ({badge})\"{badge_attr}><span class=\"citizen-ui-icon mw-ui-icon-wikimedia-bell\"></span>{badge_html}</a></div>"
        );
        out.insert_str(pos, &echo_html);
    }

    // 2. Watchlist star inside p-views list.
    if let Some(pv_start) = out.find("<nav\r\n\tid=\"p-views\"") {
        if let Some(ul_end_rel) = out[pv_start..].find("</ul>") {
            let insert_at = pv_start + ul_end_rel;
            let is_watched = user.watched.iter().any(|w| w == uri);
            let (id_attr, action, label, icon) = if is_watched {
                ("ca-unwatch", "unwatch", "Unwatch", "unStar")
            } else {
                ("ca-watch", "watch", "Watch", "star")
            };
            let watch_html = format!(
                "<li id=\"{id_attr}\" class=\"mw-list-item\"><a href=\"{uri}?action={action}\" class=\"citizen-cdx-button--size-large cdx-button cdx-button--fake-button cdx-button--fake-button--enabled cdx-button--weight-quiet\" title=\"{label}\"><span class=\"citizen-ui-icon mw-ui-icon-{icon} mw-ui-icon-wikimedia-{icon}\"></span> <span>{label}</span></a></li>"
            );
            out.insert_str(insert_at, &watch_html);
        }
    }

    // 3. Permission-based action tabs inside p-cactions (move, protect, delete).
    let page_title = uri.strip_prefix("/w/").unwrap_or("");
    let mut actions = String::new();
    if user.rights.iter().any(|r| r == "move") {
        actions.push_str(&format!(
            "<li id=\"ca-move\" class=\"mw-list-item\"><a href=\"/w/Special:MovePage/{page_title}\"><span>Move</span></a></li>"
        ));
    }
    if user.rights.iter().any(|r| r == "protect") {
        actions.push_str(&format!(
            "<li id=\"ca-protect\" class=\"mw-list-item\"><a href=\"{uri}?action=protect\"><span>Protect</span></a></li>"
        ));
    }
    if user.rights.iter().any(|r| r == "delete") {
        actions.push_str(&format!(
            "<li id=\"ca-delete\" class=\"mw-list-item\"><a href=\"{uri}?action=delete\"><span>Delete</span></a></li>"
        ));
    }
    if !actions.is_empty() {
        let empty_nav = "<nav\r\n\tid=\"p-cactions\"\r\n\tclass=\"citizen-menu mw-portlet mw-portlet-cactions emptyPortlet\"";
        if let Some(ca_start) = out.find(empty_nav) {
            let new_nav = format!(
                "<nav\r\n\tid=\"p-cactions\"\r\n\tclass=\"citizen-menu mw-portlet mw-portlet-cactions\"\r\n\taria-label=\"More\"\r\n\ttitle=\"More options\"\r\n>\r\n\t<div class=\"citizen-menu__heading\">More</div>\r\n\t<div class=\"citizen-menu__content\"><ul class=\"citizen-menu__content-list\">{actions}</ul></div></nav>"
            );
            if let Some(ca_end_rel) = out[ca_start..].find("</nav>") {
                let ca_end = ca_start + ca_end_rel + "</nav>".len();
                out.replace_range(ca_start..ca_end, &new_nav);
            }
        }
    }

    Some(out)
}

#[derive(Default)]
struct Cache {
    entries: HashMap<Key, (Instant, Body)>,
    fifo: VecDeque<Key>,
    bytes: usize,
    public_hits: u64,
    public_misses: u64,
    private_hits: u64,
    private_misses: u64,
    page_hits: u64,
    user_hits: u64,
    page_misses: u64,
    page_stores: u64,
    page_purges: u64,
    errors: u64,
}

impl Cache {
    fn format_stat(&self) -> String {
        let hits = self.public_hits + self.private_hits;
        let misses = self.public_misses + self.private_misses;
        let total = hits + misses;
        let hit_rate = if total == 0 {
            0.0
        } else {
            (hits as f64) * 100.0 / (total as f64)
        };
        format!(
            "hits={} misses={} public_hits={} public_misses={} private_hits={} private_misses={} page_hits={} user_hits={} page_misses={} page_stores={} page_purges={} errors={} hit_rate={:.1}% private_bytes={} private_entries={}\n",
            hits,
            misses,
            self.public_hits,
            self.public_misses,
            self.private_hits,
            self.private_misses,
            self.page_hits,
            self.user_hits,
            self.page_misses,
            self.page_stores,
            self.page_purges,
            self.errors,
            hit_rate,
            self.bytes,
            self.entries.len(),
        )
    }

    fn insert(&mut self, key: Key, body: Body) {
        if self.entries.contains_key(&key) {
            return;
        }
        while self.bytes + body.len() > RAM || self.entries.len() >= 2048 {
            let old = self.fifo.pop_front().unwrap();
            self.bytes -= self.entries.remove(&old).unwrap().1.len();
        }
        self.bytes += body.len();
        self.fifo.push_back(key);
        self.entries.insert(key, (Instant::now(), body));
    }

    fn get(&mut self, key: &Key) -> Option<Body> {
        while let Some(old) = self.fifo.front() {
            if self.entries[old].0.elapsed() < DAY {
                break;
            }
            let old = self.fifo.pop_front().unwrap();
            self.bytes -= self.entries.remove(&old).unwrap().1.len();
        }
        self.entries.get(key).map(|(_, v)| v.clone())
    }
}

fn file(dir: &Path, key: &Key) -> PathBuf {
    dir.join(hex_key(key))
}

fn hex_key(key: &Key) -> String {
    key.iter().map(|b| format!("{b:02x}")).collect::<String>()
}

/// Deterministic FNV-1a-based 128-bit digest (zero external crates) for page filenames.
fn page_filename(uri: &str) -> String {
    let mut h1: u64 = 0xcbf29ce484222325;
    let mut h2: u64 = 0x84222325cbf29ce4;
    for (i, &b) in uri.as_bytes().iter().enumerate() {
        h1 ^= b as u64;
        h1 = h1.wrapping_mul(0x100000001b3);
        h2 ^= b as u64 ^ (i as u64);
        h2 = h2.wrapping_mul(0x100000001b3);
    }
    format!("{h1:016x}{h2:016x}.html")
}

fn valid_host(host: &str) -> bool {
    !host.is_empty()
        && host.len() <= MAX_HOST_LEN
        && !host.starts_with('.')
        && !host.ends_with('.')
        && !host.contains("..")
        && host
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-' || b == b'.')
}

fn valid_article_uri(uri: &str) -> bool {
    uri.starts_with("/w/")
        && uri.len() > 3
        && uri.len() <= MAX_URI_LEN
        && !uri.contains('?')
        && !uri.contains('#')
        && !uri.contains("..")
        && !uri.bytes().any(|b| b < 0x20 || b == 0x7f)
}

fn page_path(dir: &Path, host: &str, uri: &str) -> Option<PathBuf> {
    if !valid_host(host) || !valid_article_uri(uri) {
        return None;
    }
    Some(dir.join("pages").join(host).join(page_filename(uri)))
}

fn load_with_ttl(path: &Path, ttl: Duration) -> Option<Body> {
    let m = fs::metadata(path).ok()?;
    if m.modified().ok()?.elapsed().ok()? >= ttl || m.len() > LIMIT as u64 || m.len() == 0 {
        return None;
    }
    let b = fs::read(path).ok()?;
    (b.len() == m.len() as usize).then(|| Arc::new(b))
}

fn prune_pages(dir: &Path) {
    let pages_dir = dir.join("pages");
    let Ok(hosts) = fs::read_dir(&pages_dir) else {
        return;
    };
    let mut files = Vec::new();
    let mut total = 0u64;
    for host_entry in hosts.flatten() {
        let hpath = host_entry.path();
        if !hpath.is_dir() {
            continue;
        }
        let Ok(entries) = fs::read_dir(&hpath) else {
            continue;
        };
        for entry in entries.flatten() {
            let p = entry.path();
            if p.extension().and_then(|s| s.to_str()) != Some("html") {
                continue;
            }
            let Ok(m) = entry.metadata() else { continue };
            let age = m.modified().ok().and_then(|t| t.elapsed().ok()).unwrap_or(PAGE_TTL);
            if age >= PAGE_TTL {
                let _ = fs::remove_file(&p);
                continue;
            }
            total += m.len();
            files.push((age, m.len(), p));
        }
    }
    files.sort_unstable();
    while total > 128 << 20 || files.len() > 10000 {
        let (_, len, path) = files.pop().unwrap();
        let _ = fs::remove_file(path);
        total = total.saturating_sub(len);
    }
}

fn prune(dir: &Path) -> io::Result<()> {
    let mut files = Vec::new();
    let mut total = 0;
    for entry in fs::read_dir(dir)?.flatten() {
        let name = entry.file_name();
        let name = name.to_string_lossy();
        if name.len() != 64 || !name.bytes().all(|b| b.is_ascii_hexdigit()) {
            continue;
        }
        let Ok(m) = entry.metadata() else { continue };
        let age = m.modified()?.elapsed().unwrap_or(DAY);
        if age >= DAY {
            let _ = fs::remove_file(entry.path());
            continue;
        }
        total += m.len();
        files.push((age, m.len(), entry.path()));
    }
    files.sort_unstable();
    while total > 512 << 20 || files.len() > 30000 {
        let (_, len, path) = files.pop().unwrap();
        fs::remove_file(path)?;
        total -= len;
    }
    prune_pages(dir);
    Ok(())
}

fn read_part(s: &mut UnixStream) -> io::Result<Vec<u8>> {
    let mut size = [0; 4];
    s.read_exact(&mut size)?;
    let len = u32::from_be_bytes(size) as usize;
    if len > LIMIT {
        return Err(io::ErrorKind::InvalidData.into());
    }
    let mut v = vec![0; len];
    s.read_exact(&mut v)?;
    Ok(v)
}

fn read_short(s: &mut UnixStream, max_len: usize) -> io::Result<String> {
    let mut size = [0; 2];
    s.read_exact(&mut size)?;
    let len = u16::from_be_bytes(size) as usize;
    if len == 0 || len > max_len {
        return Err(io::ErrorKind::InvalidData.into());
    }
    let mut v = vec![0; len];
    s.read_exact(&mut v)?;
    String::from_utf8(v).map_err(|_| io::ErrorKind::InvalidData.into())
}

fn serve_unix(mut s: UnixStream, cache: &Mutex<Cache>, dir: &Path) -> io::Result<()> {
    s.set_read_timeout(Some(Duration::from_secs(3)))?;
    s.set_write_timeout(Some(Duration::from_secs(1)))?;
    let mut tag = [0; 4];
    s.read_exact(&mut tag)?;
    if &tag == b"STAT" {
        let stat = cache.lock().unwrap().format_stat();
        return s.write_all(stat.as_bytes());
    }
    if &tag == b"CWF1" {
        let host = read_short(&mut s, MAX_HOST_LEN)?.to_ascii_lowercase();
        let uri = read_short(&mut s, MAX_URI_LEN)?;
        let html = read_part(&mut s)?;
        let Some(path) = page_path(dir, &host, &uri) else {
            return Err(io::ErrorKind::InvalidData.into());
        };
        if html.is_empty() {
            return Err(io::ErrorKind::InvalidData.into());
        }
        let mut c = cache.lock().unwrap();
        let parent = path.parent().unwrap();
        let tmp = dir.join(".page-incoming");
        if fs::create_dir_all(parent)
            .and_then(|_| fs::write(&tmp, &html))
            .and_then(|_| fs::rename(&tmp, &path))
            .is_err()
        {
            c.errors += 1;
            eprintln!("full-page storage unavailable");
            return s.write_all(b"E");
        }
        c.page_stores += 1;
        if c.page_stores % 128 == 0 {
            drop(c);
            prune_pages(dir);
        }
        return s.write_all(b"O");
    }
    if &tag == b"PRGU" {
        let host = read_short(&mut s, MAX_HOST_LEN)?.to_ascii_lowercase();
        let uri = read_short(&mut s, MAX_URI_LEN)?;
        if let Some(path) = page_path(dir, &host, &uri) {
            let _ = fs::remove_file(path);
            cache.lock().unwrap().page_purges += 1;
        }
        return s.write_all(b"O");
    }
    if &tag == b"PRGH" {
        let host = read_short(&mut s, MAX_HOST_LEN)?.to_ascii_lowercase();
        if valid_host(&host) {
            let host_dir = dir.join("pages").join(host);
            if host_dir.is_dir() {
                let _ = fs::remove_dir_all(host_dir);
            }
            cache.lock().unwrap().page_purges += 1;
        }
        return s.write_all(b"O");
    }
    let public = match &tag {
        b"CWP1" => true,
        b"CWS1" => false,
        _ => return Err(io::ErrorKind::InvalidData.into()),
    };
    let mut key = [0; 32];
    s.read_exact(&mut key)?;
    let path = file(dir, &key);
    let cached = if public {
        load_with_ttl(&path, DAY)
    } else {
        cache.lock().unwrap().get(&key)
    };
    let hit = cached.is_some();
    s.write_all(if hit { b"H" } else { b"M" })?;
    let body = match cached {
        Some(b) => b,
        None => {
            let b = Arc::new(read_part(&mut s)?);
            if b.is_empty() {
                return Err(io::ErrorKind::InvalidData.into());
            }
            b
        }
    };
    let prefix = read_part(&mut s)?;
    let suffix = read_part(&mut s)?;
    s.write_all(&((prefix.len() + body.len() + suffix.len()) as u32).to_be_bytes())?;
    s.write_all(&prefix)?;
    s.write_all(&body)?;
    s.write_all(&suffix)?;
    let mut c = cache.lock().unwrap();
    if hit {
        if public {
            c.public_hits += 1;
        } else {
            c.private_hits += 1;
        }
    } else if public {
        c.public_misses += 1;
        // The mutex serializes writers. Readers see only complete artifacts.
        let tmp = dir.join(".incoming");
        if fs::write(&tmp, body.as_slice())
            .and_then(|_| fs::rename(&tmp, &path))
            .is_err()
        {
            c.errors += 1;
            eprintln!("article storage unavailable");
        }
        if c.public_misses % 128 == 0 {
            drop(c);
            if let Err(err) = prune(dir) {
                cache.lock().unwrap().errors += 1;
                eprintln!("cache prune failed: {err}");
            }
        }
    } else {
        c.private_misses += 1;
        c.insert(key, body);
    }
    Ok(())
}

fn serve_http(
    mut s: TcpStream,
    cache: &Mutex<Cache>,
    dir: &Path,
    recent_key: Option<&[u8]>,
) -> io::Result<()> {
    s.set_read_timeout(Some(Duration::from_secs(1)))?;
    s.set_write_timeout(Some(Duration::from_secs(2)))?;
    let mut buf = [0u8; 8192];
    let mut filled = 0usize;
    loop {
        if filled >= buf.len() {
            return write_http_miss(&mut s, "skip");
        }
        let n = s.read(&mut buf[filled..])?;
        if n == 0 {
            return Ok(());
        }
        filled += n;
        if buf[..filled].windows(4).any(|w| w == b"\r\n\r\n") {
            break;
        }
    }
    let req = match std::str::from_utf8(&buf[..filled]) {
        Ok(t) => t,
        Err(_) => return write_http_miss(&mut s, "skip"),
    };
    let mut lines = req.split("\r\n");
    let Some(request_line) = lines.next() else {
        return write_http_miss(&mut s, "skip");
    };
    let mut parts = request_line.split_whitespace();
    let (Some(method), Some(uri), Some(_)) = (parts.next(), parts.next(), parts.next()) else {
        return write_http_miss(&mut s, "skip");
    };
    if method != "GET" || !valid_article_uri(uri) {
        return write_http_miss(&mut s, "skip");
    }
    let mut host = "";
    let mut cookie: Option<&str> = None;
    for line in lines {
        if line.is_empty() {
            break;
        }
        let Some((name, val)) = line.split_once(':') else {
            continue;
        };
        let name = name.trim();
        let val = val.trim();
        if name.eq_ignore_ascii_case("authorization") {
            return write_http_miss(&mut s, "skip");
        }
        if name.eq_ignore_ascii_case("cookie") {
            cookie = Some(val);
        }
        if name.eq_ignore_ascii_case("host") {
            host = val.split(':').next().unwrap_or("");
        }
    }
    let host_lc = host.to_ascii_lowercase();
    let Some(path) = page_path(dir, &host_lc, uri) else {
        return write_http_miss(&mut s, "skip");
    };
    if let Some(cookie_hdr) = cookie {
        let Some(key) = recent_key else {
            return write_http_miss(&mut s, "skip");
        };
        let Some(grant) = parse_cookie_value(cookie_hdr, "__Host-cw-verified") else {
            return write_http_miss(&mut s, "skip");
        };
        let now = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_secs())
            .unwrap_or(0);
        let Some(id) = verify_recent_grant(grant, &host_lc, key, now) else {
            return write_http_miss(&mut s, "skip");
        };
        let Some(body) = load_with_ttl(&path, PAGE_TTL) else {
            cache.lock().unwrap().page_misses += 1;
            return write_http_miss(&mut s, "miss");
        };
        let Some((status, profile_json)) = redis_get_pair(
            REDIS_ADDR,
            &format!("recent:{id}"),
            &format!("cwrender:user:{id}"),
        ) else {
            return write_http_miss(&mut s, "skip");
        };
        if status != "active" {
            return write_http_miss(&mut s, "skip");
        }
        let Some(user) = parse_render_user(&profile_json) else {
            return write_http_miss(&mut s, "skip");
        };
        let Ok(html_str) = std::str::from_utf8(&body) else {
            return write_http_miss(&mut s, "skip");
        };
        let Some(personalized) = personalize_citizen_html(html_str, uri, &user) else {
            return write_http_miss(&mut s, "skip");
        };
        cache.lock().unwrap().user_hits += 1;
        let header = format!(
            "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=UTF-8\r\nCache-Control: private, no-store\r\nVary: Accept-Encoding, Accept-Language, Cookie, Authorization\r\nX-Content-Type-Options: nosniff\r\nX-CW-Render: user-hit\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
            personalized.len()
        );
        s.write_all(header.as_bytes())?;
        s.write_all(personalized.as_bytes())?;
        return Ok(());
    }
    match load_with_ttl(&path, PAGE_TTL) {
        Some(body) => {
            cache.lock().unwrap().page_hits += 1;
            let header = format!(
                "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=UTF-8\r\nCache-Control: s-maxage=900, must-revalidate, max-age=0\r\nVary: Accept-Encoding, Accept-Language, Cookie, Authorization\r\nX-Content-Type-Options: nosniff\r\nX-CW-Render: full-hit\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                body.len()
            );
            s.write_all(header.as_bytes())?;
            s.write_all(&body)?;
            Ok(())
        }
        None => {
            cache.lock().unwrap().page_misses += 1;
            write_http_miss(&mut s, "miss")
        }
    }
}

fn write_http_miss(s: &mut TcpStream, reason: &str) -> io::Result<()> {
    let resp = format!(
        "HTTP/1.1 404 Not Found\r\nX-CW-Render: {reason}\r\nCache-Control: private, no-store\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
    );
    s.write_all(resp.as_bytes())
}

fn main() -> io::Result<()> {
    let dir = Path::new("/var/cache/cloudwiki-render");
    prune(dir)?;
    let path = "/run/cloudwiki-render/assemble.sock";
    if Path::new(path).exists() {
        fs::remove_file(path)?;
    }
    let recent_key: Option<Vec<u8>> = fs::read(RECENT_KEY_PATH)
        .ok()
        .filter(|k| k.len() == 32);
    let recent_ref = recent_key.as_deref();
    let listener = UnixListener::bind(path)?;
    fs::set_permissions(path, fs::Permissions::from_mode(0o660))?;
    let http_listener = TcpListener::bind(HTTP_BIND)?;
    let cache = Mutex::new(Cache::default());
    thread::scope(|scope| {
        for _ in 0..4 {
            scope.spawn(|| {
                for s in listener.incoming().flatten() {
                    if serve_unix(s, &cache, dir).is_err() {
                        cache.lock().unwrap().errors += 1;
                    }
                }
            });
        }
        for _ in 0..4 {
            scope.spawn(|| {
                for s in http_listener.incoming().flatten() {
                    let _ = serve_http(s, &cache, dir, recent_ref);
                }
            });
        }
    });
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::{SystemTime, UNIX_EPOCH};

    fn temp_dir(label: &str) -> PathBuf {
        let nanos = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap()
            .as_nanos();
        let dir = std::env::temp_dir().join(format!("cloudwiki-render-{label}-{nanos}"));
        fs::create_dir_all(&dir).unwrap();
        dir
    }

    fn roundtrip(
        tag: &[u8; 4],
        key: Key,
        body: Option<&[u8]>,
        prefix: &[u8],
        suffix: &[u8],
        cache: &Mutex<Cache>,
        dir: &Path,
    ) -> (u8, Vec<u8>) {
        let (mut client, server) = UnixStream::pair().unwrap();
        let dir_buf = dir.to_path_buf();
        thread::scope(|scope| {
            let h = scope.spawn(move || serve_unix(server, cache, &dir_buf));
            client.write_all(tag).unwrap();
            client.write_all(&key).unwrap();
            let mut status = [0u8; 1];
            client.read_exact(&mut status).unwrap();
            if status[0] == b'M' {
                let b = body.expect("body required on miss");
                client.write_all(&(b.len() as u32).to_be_bytes()).unwrap();
                client.write_all(b).unwrap();
            }
            for part in [prefix, suffix] {
                client.write_all(&(part.len() as u32).to_be_bytes()).unwrap();
                client.write_all(part).unwrap();
            }
            let mut size = [0u8; 4];
            client.read_exact(&mut size).unwrap();
            let mut out = vec![0u8; u32::from_be_bytes(size) as usize];
            client.read_exact(&mut out).unwrap();
            h.join().unwrap().unwrap();
            (status[0], out)
        })
    }

    fn send_page_cmd(
        tag: &[u8; 4],
        host: &str,
        uri: Option<&str>,
        html: Option<&[u8]>,
        cache: &Mutex<Cache>,
        dir: &Path,
    ) -> u8 {
        let (mut client, server) = UnixStream::pair().unwrap();
        let dir_buf = dir.to_path_buf();
        thread::scope(|scope| {
            let h = scope.spawn(move || serve_unix(server, cache, &dir_buf));
            client.write_all(tag).unwrap();
            client.write_all(&(host.len() as u16).to_be_bytes()).unwrap();
            client.write_all(host.as_bytes()).unwrap();
            if let Some(u) = uri {
                client.write_all(&(u.len() as u16).to_be_bytes()).unwrap();
                client.write_all(u.as_bytes()).unwrap();
            }
            if let Some(b) = html {
                client.write_all(&(b.len() as u32).to_be_bytes()).unwrap();
                client.write_all(b).unwrap();
            }
            let mut resp = [0u8; 1];
            client.read_exact(&mut resp).unwrap();
            h.join().unwrap().unwrap();
            resp[0]
        })
    }

    fn http_get(raw: &str, cache: &Mutex<Cache>, dir: &Path) -> String {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let dir_buf = dir.to_path_buf();
        thread::scope(|scope| {
            let h = scope.spawn(move || {
                let (conn, _) = listener.accept().unwrap();
                serve_http(conn, cache, &dir_buf, None).unwrap();
            });
            let mut client = TcpStream::connect(addr).unwrap();
            client.write_all(raw.as_bytes()).unwrap();
            let mut out = String::new();
            client.read_to_string(&mut out).unwrap();
            h.join().unwrap();
            out
        })
    }

    #[test]
    fn hmac_grant_and_personalization_work() {
        // RFC 4231 test case 2.
        assert_eq!(
            hmac_sha256_hex(b"Jefe", b"what do ya want for nothing?"),
            "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843"
        );

        let key = [7u8; 32];
        let id = "a".repeat(64);
        let exp = 2000u64;
        let sig = hmac_sha256_hex(&key, format!("recent-v1\nmeta.nozomi.wiki\n{exp}.{id}").as_bytes());
        let grant = format!("{exp}.{id}.{sig}");
        assert_eq!(verify_recent_grant(&grant, "meta.nozomi.wiki", &key, 1000).as_deref(), Some(id.as_str()));
        assert_eq!(verify_recent_grant(&grant, "other.nozomi.wiki", &key, 1000), None);
        assert_eq!(verify_recent_grant(&grant, "meta.nozomi.wiki", &key, 2500), None);

        let pj = "{\"id\":42,\"u\":\"Alice\",\"groups\":[\"*\",\"user\"],\"rights\":[\"edit\",\"move\",\"delete\"],\"unread\":3,\"watched\":[\"/w/Terms_of_Use\"],\"skin\":\"citizen\",\"lang\":\"en\",\"blocked\":false}";
        let resp = format!("*2\r\n$6\r\nactive\r\n${}\r\n{pj}\r\n", pj.len());
        let (st, pj) = parse_resp_mget2(resp.as_bytes()).unwrap();
        assert_eq!(st, "active");
        let user = parse_render_user(&pj).unwrap();
        assert_eq!(user.id, 42);
        assert_eq!(user.name, "Alice");
        assert_eq!(user.unread, 3);
        assert_eq!(user.rights, vec!["edit", "move", "delete"]);
        assert_eq!(user.watched, vec!["/w/Terms_of_Use"]);
        assert!(parse_render_user("{\"id\":42,\"u\":\"Alice\",\"groups\":[\"*\"],\"skin\":\"vector\",\"blocked\":false}").is_none());
        assert!(parse_render_user("{\"id\":42,\"u\":\"Alice\",\"groups\":[\"*\"],\"skin\":\"citizen\",\"blocked\":true}").is_none());

        let sample = "RLCONF={\"wgUserName\":null,\"wgUserGroups\":[\"*\"]}<div class=\"citizen-userMenu citizen-header__item citizen-dropdown\"><div class=\"citizen-userInfo\">\n\t<div class=\"citizen-userInfo-title\">\n\t\t<div>Not logged in</div>\n\t</div>\n</div>\n\t\t\t\t\t\t<nav\r\n\tid=\"p-user-interface-preferences\"></nav><nav\r\n\tid=\"p-personal\"><a href=\"/w/Special:UserLogin\">Log in</a></nav><nav\r\n\tid=\"p-views\"><ul class=\"citizen-menu__content-list\"><li id=\"ca-view\">Read</li></ul></nav><nav\r\n\tid=\"p-cactions\"\r\n\tclass=\"citizen-menu mw-portlet mw-portlet-cactions emptyPortlet\"><ul></ul></nav>";
        let out = personalize_citizen_html(sample, "/w/Terms_of_Use", &user).unwrap();
        assert!(out.contains("\"wgUserName\":\"Alice\",\"wgUserId\":42"));
        assert!(out.contains("\"wgUserGroups\":[\"*\",\"user\"]"));
        assert!(out.contains("/w/User:Alice"));
        assert!(out.contains("pt-logout"));
        assert!(out.contains("pt-notifications-alert"));
        assert!(out.contains("data-counter-num=\"3\""));
        assert!(out.contains("id=\"ca-unwatch\""));
        assert!(out.contains("id=\"ca-move\""));
        assert!(out.contains("id=\"ca-delete\""));
        assert!(!out.contains("id=\"ca-protect\""));
        assert!(!out.contains("emptyPortlet"));
        assert!(!out.contains("Not logged in"));

        // Unwatched page gets ca-watch.
        let out2 = personalize_citizen_html(sample, "/w/Other_Page", &user).unwrap();
        assert!(out2.contains("id=\"ca-watch\""));
    }

    #[test]
    fn public_and_private_caches_are_isolated() {
        let dir = temp_dir("iso");
        let cache = Mutex::new(Cache::default());
        let pub_key = [1u8; 32];
        let priv_a = [2u8; 32];
        let priv_b = [3u8; 32];

        let (st, doc) = roundtrip(b"CWP1", pub_key, Some(b"<p>pub</p>"), b"[", b"]", &cache, &dir);
        assert_eq!(st, b'M');
        assert_eq!(doc, b"[<p>pub</p>]");
        assert!(file(&dir, &pub_key).exists());
        assert_eq!(cache.lock().unwrap().bytes, 0);

        let (st, doc) = roundtrip(b"CWP1", pub_key, None, b"{", b"}", &cache, &dir);
        assert_eq!(st, b'H');
        assert_eq!(doc, b"{<p>pub</p>}");

        let (st, doc) = roundtrip(b"CWS1", priv_a, Some(b"<p>a</p>"), b"(", b")", &cache, &dir);
        assert_eq!(st, b'M');
        assert_eq!(doc, b"(<p>a</p>)");
        assert!(!file(&dir, &priv_a).exists());

        let (st, doc) = roundtrip(b"CWS1", priv_a, None, b"<", b">", &cache, &dir);
        assert_eq!(st, b'H');
        assert_eq!(doc, b"<<p>a</p>>");

        let (st, doc) = roundtrip(b"CWS1", priv_b, Some(b"<p>b</p>"), b"(", b")", &cache, &dir);
        assert_eq!(st, b'M');
        assert_eq!(doc, b"(<p>b</p>)");

        let stat = cache.lock().unwrap().format_stat();
        assert!(stat.starts_with(
            "hits=2 misses=3 public_hits=1 public_misses=1 private_hits=1 private_misses=2 "
        ));
        assert!(stat.contains("private_entries=2\n"));
        let _ = fs::remove_dir_all(&dir);
    }

    #[test]
    fn full_page_store_hit_skip_and_purge() {
        let dir = temp_dir("page");
        let cache = Mutex::new(Cache::default());

        // Miss before store.
        let r = http_get(
            "GET /w/Main_Page HTTP/1.1\r\nHost: meta.nozomi.wiki\r\n\r\n",
            &cache,
            &dir,
        );
        assert!(r.starts_with("HTTP/1.1 404 Not Found\r\n"));
        assert!(r.contains("X-CW-Render: miss\r\n"));

        // Store full HTML.
        assert_eq!(
            send_page_cmd(
                b"CWF1",
                "meta.nozomi.wiki",
                Some("/w/Main_Page"),
                Some(b"<!doctype html><html>ok</html>"),
                &cache,
                &dir,
            ),
            b'O'
        );

        // Anonymous hit skips PHP.
        let r = http_get(
            "GET /w/Main_Page HTTP/1.1\r\nHost: meta.nozomi.wiki\r\n\r\n",
            &cache,
            &dir,
        );
        assert!(r.starts_with("HTTP/1.1 200 OK\r\n"));
        assert!(r.contains("X-CW-Render: full-hit\r\n"));
        assert!(r.ends_with("<!doctype html><html>ok</html>"));

        // Cookie / Authorization / query always return skip.
        let r = http_get(
            "GET /w/Main_Page HTTP/1.1\r\nHost: meta.nozomi.wiki\r\nCookie: a=b\r\n\r\n",
            &cache,
            &dir,
        );
        assert!(r.contains("X-CW-Render: skip\r\n"));
        let r = http_get(
            "GET /w/Main_Page?action=edit HTTP/1.1\r\nHost: meta.nozomi.wiki\r\n\r\n",
            &cache,
            &dir,
        );
        assert!(r.contains("X-CW-Render: skip\r\n"));

        // URL purge removes single page.
        assert_eq!(
            send_page_cmd(b"PRGU", "meta.nozomi.wiki", Some("/w/Main_Page"), None, &cache, &dir),
            b'O'
        );
        let r = http_get(
            "GET /w/Main_Page HTTP/1.1\r\nHost: meta.nozomi.wiki\r\n\r\n",
            &cache,
            &dir,
        );
        assert!(r.contains("X-CW-Render: miss\r\n"));

        // Host purge wipes host directory.
        send_page_cmd(
            b"CWF1",
            "meta.nozomi.wiki",
            Some("/w/Page_One"),
            Some(b"<p>1</p>"),
            &cache,
            &dir,
        );
        send_page_cmd(b"PRGH", "meta.nozomi.wiki", None, None, &cache, &dir);
        let r = http_get(
            "GET /w/Page_One HTTP/1.1\r\nHost: meta.nozomi.wiki\r\n\r\n",
            &cache,
            &dir,
        );
        assert!(r.contains("X-CW-Render: miss\r\n"));

        let stat = cache.lock().unwrap().format_stat();
        assert!(stat.contains("page_hits=1 user_hits=0 page_misses=3 page_stores=2 page_purges=2 "));
        let _ = fs::remove_dir_all(&dir);
    }

    #[test]
    fn stat_is_single_line_and_bad_tag_fails_cleanly() {
        let dir = temp_dir("err");
        let cache = Mutex::new(Cache::default());

        let (mut client, server) = UnixStream::pair().unwrap();
        let res = thread::scope(|scope| {
            let h = scope.spawn(|| serve_unix(server, &cache, &dir));
            client.write_all(b"NOPE").unwrap();
            h.join().unwrap()
        });
        assert!(res.is_err());

        let (mut client, server) = UnixStream::pair().unwrap();
        let mut buf = vec![0u8; 1024];
        let n = thread::scope(|scope| {
            let h = scope.spawn(|| serve_unix(server, &cache, &dir));
            client.write_all(b"STAT").unwrap();
            let n = client.read(&mut buf).unwrap();
            h.join().unwrap().unwrap();
            n
        });
        let text = std::str::from_utf8(&buf[..n]).unwrap();
        assert!(text.ends_with('\n'));
        assert!(text.contains("private_bytes=0"));
        let _ = fs::remove_dir_all(&dir);
    }
}
