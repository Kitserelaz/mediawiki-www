// Local-only Citizen Mustache renderer, body cache, and personalized article server.
// Compiles and executes Citizen's actual *.mustache templates natively in Rust.
mod json;
mod mustache;

use json::{parse_json, to_json_string, JsonValue};
use mustache::TemplateSet;
use std::{
    collections::{HashMap, VecDeque},
    env, fs,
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
const BUNDLE_LIMIT: usize = 6 << 20;
const RAM: usize = 16 << 20;
const DAY: Duration = Duration::from_secs(86400);
const PAGE_TTL: Duration = DAY;
const HTTP_BIND: &str = "127.0.0.1:8931";
const REDIS_ADDR: &str = "127.0.0.1:16381";
const RECENT_KEY_PATH: &str = "/etc/cloudwiki/secrets/recent-key";
const DEFAULT_TEMPLATES_DIR: &str = "/srv/cloudwiki/current/mediawiki/skins/Citizen/templates";
const DEFAULT_VECTOR_TEMPLATES_DIR: &str =
    "/srv/cloudwiki/current/mediawiki/skins/Vector/includes/templates";
const MAX_HOST_LEN: usize = 253;
const MAX_URI_LEN: usize = 2048;

type Key = [u8; 32];
type Body = Arc<Vec<u8>>;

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
            let t1 = hh
                .wrapping_add(s1)
                .wrapping_add(ch)
                .wrapping_add(SHA256_K[i])
                .wrapping_add(w[i]);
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
struct GroupBadge {
    group: String,
    label: String,
    href: Option<String>,
}

#[derive(Debug, Clone)]
struct UserStat {
    label: String,
    value: String,
}

#[derive(Debug, Clone)]
struct UserMenuItem {
    id: String,
    class: String,
    href: String,
    text: String,
    icon: Option<String>,
    title: Option<String>,
    accesskey: Option<String>,
}

#[derive(Debug, Clone)]
struct RenderUser {
    id: u64,
    name: String,
    realname: String,
    edit_count: u64,
    registration: String,
    registration_ms: Option<u64>,
    first_registration_ms: Option<u64>,
    has_centralauth: bool,
    global_groups: Vec<String>,
    has_echo: bool,
    echo_seen_time: Option<(String, String)>,
    has_uls: bool,
    uls_babel_languages: Vec<String>,
    new_talk: bool,
    groups: Vec<String>,
    group_badges: Vec<GroupBadge>,
    stats: Vec<UserStat>,
    rights: Vec<String>,
    unread: u64,
    watched: Vec<String>,
    cookie_dismissed: bool,
    user_menu: Vec<UserMenuItem>,
    sidebar_data: Option<JsonValue>,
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

fn redis_get_quint(
    addr: &str,
    key1: &str,
    key2: &str,
    key3: &str,
    key4: &str,
    key5: &str,
) -> Option<(String, String, Option<String>, Option<String>, Option<String>)> {
    let mut s = TcpStream::connect_timeout(&addr.parse().ok()?, Duration::from_millis(100)).ok()?;
    s.set_read_timeout(Some(Duration::from_millis(150))).ok()?;
    s.set_write_timeout(Some(Duration::from_millis(100))).ok()?;
    let cmd = format!(
        "*6\r\n$4\r\nMGET\r\n${}\r\n{key1}\r\n${}\r\n{key2}\r\n${}\r\n{key3}\r\n${}\r\n{key4}\r\n${}\r\n{key5}\r\n",
        key1.len(),
        key2.len(),
        key3.len(),
        key4.len(),
        key5.len()
    );
    s.write_all(cmd.as_bytes()).ok()?;
    let mut buf = Vec::with_capacity(8192);
    let mut tmp = [0u8; 4096];
    loop {
        let n = s.read(&mut tmp).ok()?;
        if n == 0 {
            break;
        }
        buf.extend_from_slice(&tmp[..n]);
        if let Some(quint) = parse_resp_mget5(&buf) {
            return Some(quint);
        }
        if buf.len() > 262144 {
            return None;
        }
    }
    None
}

fn parse_resp_mget5(
    data: &[u8],
) -> Option<(String, String, Option<String>, Option<String>, Option<String>)> {
    if !data.starts_with(b"*5\r\n") {
        return None;
    }
    let mut pos = 4usize;
    let mut out: Vec<Option<String>> = Vec::with_capacity(5);
    for idx in 0..5 {
        if pos >= data.len() || data[pos] != b'$' {
            return None;
        }
        let end = data[pos..].windows(2).position(|w| w == b"\r\n")?;
        let len_str = std::str::from_utf8(&data[pos + 1..pos + end]).ok()?;
        let len: isize = len_str.parse().ok()?;
        if len < 0 {
            if idx < 2 {
                return None;
            }
            out.push(None);
            pos += end + 2;
            continue;
        }
        let start = pos + end + 2;
        let finish = start + (len as usize);
        if finish + 2 > data.len() {
            return None;
        }
        out.push(Some(String::from_utf8(data[start..finish].to_vec()).ok()?));
        pos = finish + 2;
    }
    Some((
        out[0].clone()?,
        out[1].clone()?,
        out[2].clone(),
        out[3].clone(),
        out[4].clone(),
    ))
}

fn parse_user_menu(raw: &str) -> Vec<UserMenuItem> {
    let Ok(JsonValue::Array(arr)) = parse_json(raw) else {
        return Vec::new();
    };
    arr.iter()
        .filter_map(|item| {
            let id = item.get("id")?.as_str()?.to_string();
            let href = item.get("href")?.as_str()?.to_string();
            let text = item.get("text")?.as_str()?.to_string();
            if id.is_empty() || href.is_empty() || text.is_empty() {
                return None;
            }
            let class = item
                .get("class")
                .and_then(|v| v.as_str())
                .filter(|s| !s.is_empty())
                .unwrap_or("mw-list-item")
                .to_string();
            let icon = item
                .get("icon")
                .and_then(|v| v.as_str())
                .filter(|s| !s.is_empty())
                .map(str::to_string);
            let title = item
                .get("title")
                .and_then(|v| v.as_str())
                .filter(|s| !s.is_empty())
                .map(str::to_string);
            let accesskey = item
                .get("accesskey")
                .and_then(|v| v.as_str())
                .filter(|s| !s.is_empty())
                .map(str::to_string);
            Some(UserMenuItem {
                id,
                class,
                href,
                text,
                icon,
                title,
                accesskey,
            })
        })
        .collect()
}

fn parse_render_user(raw_json: &str) -> Option<RenderUser> {
    let val = parse_json(raw_json).ok()?;
    if val.get("blocked")?.as_bool()? {
        return None;
    }
    let skin = val.get("skin")?.as_str()?;
    if skin != "citizen" && skin != "vector-2022" && skin != "vector" {
        return None;
    }
    let id = val.get("id")?.as_u64()?;
    if id == 0 {
        return None;
    }
    let name = val.get("u")?.as_str()?.to_string();
    if name.is_empty() {
        return None;
    }
    let realname = val
        .get("realname")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    let edit_count = val.get("edit_count").and_then(|v| v.as_u64()).unwrap_or(0);
    let registration = val
        .get("registration")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    let registration_ms = val.get("registration_ms").and_then(|v| v.as_u64());
    let first_registration_ms = val.get("first_registration_ms").and_then(|v| v.as_u64());
    let has_centralauth = val
        .get("has_centralauth")
        .and_then(|v| v.as_bool())
        .unwrap_or(false);
    let global_groups: Vec<String> = val
        .get("global_groups")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|v| v.as_str().map(str::to_string))
                .collect()
        })
        .unwrap_or_default();
    let has_echo = val
        .get("has_echo")
        .and_then(|v| v.as_bool())
        .unwrap_or(false);
    let echo_seen_time = val.get("echo_seen_time").and_then(|obj| {
        let alert = obj.get("alert")?.as_str()?.to_string();
        let message = obj.get("message")?.as_str()?.to_string();
        Some((alert, message))
    });
    let has_uls = val
        .get("has_uls")
        .and_then(|v| v.as_bool())
        .unwrap_or(false);
    let uls_babel_languages: Vec<String> = val
        .get("uls_babel_languages")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|v| v.as_str().map(str::to_string))
                .collect()
        })
        .unwrap_or_default();
    let new_talk = val.get("new_talk").and_then(|v| v.as_bool()).unwrap_or(false);
    let cookie_dismissed = val
        .get("cookie_dismissed")
        .and_then(|v| v.as_bool())
        .unwrap_or(false);
    let custom_assets = val
        .get("custom_assets")
        .and_then(|v| v.as_bool())
        .unwrap_or(false);
    if custom_assets {
        return None;
    }
    let groups: Vec<String> = val
        .get("groups")?
        .as_array()?
        .iter()
        .filter_map(|v| v.as_str().map(str::to_string))
        .collect();
    if groups.is_empty() {
        return None;
    }
    let rights: Vec<String> = val
        .get("rights")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|v| v.as_str().map(str::to_string))
                .collect()
        })
        .unwrap_or_default();
    let unread = val.get("unread").and_then(|v| v.as_u64()).unwrap_or(0);
    let watched: Vec<String> = val
        .get("watched")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|v| v.as_str().map(str::to_string))
                .collect()
        })
        .unwrap_or_default();
    let group_badges: Vec<GroupBadge> = val
        .get("group_badges")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|item| {
                    let g = item.get("group")?.as_str()?.to_string();
                    let label = item.get("label")?.as_str()?.to_string();
                    let href = item
                        .get("href")
                        .and_then(|h| h.as_str())
                        .filter(|s| !s.is_empty())
                        .map(str::to_string);
                    Some(GroupBadge {
                        group: g,
                        label,
                        href,
                    })
                })
                .collect()
        })
        .unwrap_or_default();
    let stats: Vec<UserStat> = val
        .get("stats")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|item| {
                    Some(UserStat {
                        label: item.get("label")?.as_str()?.to_string(),
                        value: item.get("value")?.as_str()?.to_string(),
                    })
                })
                .collect()
        })
        .unwrap_or_default();

    Some(RenderUser {
        id,
        name,
        realname,
        edit_count,
        registration,
        registration_ms,
        first_registration_ms,
        has_centralauth,
        global_groups,
        has_echo,
        echo_seen_time,
        has_uls,
        uls_babel_languages,
        new_talk,
        cookie_dismissed,
        groups,
        group_badges,
        stats,
        rights,
        unread,
        watched,
        user_menu: Vec::new(),
        sidebar_data: None,
    })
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

fn make_citizen_link(href: &str, text: &str, icon: Option<&str>, extra_attrs: &[(&str, &str)]) -> JsonValue {
    let mut attrs = vec![JsonValue::Object(vec![
        ("key".into(), JsonValue::Str("href".into())),
        ("value".into(), JsonValue::Str(href.into())),
    ])];
    for &(k, v) in extra_attrs {
        attrs.push(JsonValue::Object(vec![
            ("key".into(), JsonValue::Str(k.into())),
            ("value".into(), JsonValue::Str(v.into())),
        ]));
    }
    JsonValue::Object(vec![
        ("href".into(), JsonValue::Str(href.into())),
        (
            "icon".into(),
            match icon {
                Some(ic) => JsonValue::Str(ic.into()),
                None => JsonValue::Null,
            },
        ),
        ("text".into(), JsonValue::Str(text.into())),
        ("array-attributes".into(), JsonValue::Array(attrs)),
    ])
}

fn make_menu_item(item_id: &str, item_class: &str, link: Option<JsonValue>, plain_text: &str) -> JsonValue {
    JsonValue::Object(vec![
        (
            "array-links".into(),
            link.unwrap_or(JsonValue::Null),
        ),
        ("item-class".into(), JsonValue::Str(item_class.into())),
        ("item-id".into(), JsonValue::Str(item_id.into())),
        ("text".into(), JsonValue::Str(plain_text.into())),
    ])
}

/// Mutate Citizen's Mustache template data tree directly so `skin.mustache` and all 43
/// Citizen partials (`Notifications.mustache`, `UserInfo.mustache`, `UserMenu.mustache`,
/// `PageTools.mustache`, `PageTools__more.mustache`, `Menu.mustache`, `Link.mustache`,
/// `Icon.mustache`) render personalized UI natively in Rust.
fn user_satisfies_restrictions(levels: &[String], user: &RenderUser) -> bool {
    for lvl in levels {
        if lvl.is_empty() {
            continue;
        }
        let ok = match lvl.as_str() {
            "sysop" | "editprotected" => user.rights.iter().any(|r| r == "editprotected"),
            "autoconfirmed" | "editsemiprotected" => user
                .rights
                .iter()
                .any(|r| r == "editsemiprotected" || r == "editprotected"),
            other => {
                user.rights.iter().any(|r| r == other || r == "editprotected")
                    || user.groups.iter().any(|g| g == other)
            }
        };
        if !ok {
            return false;
        }
    }
    true
}

fn user_can_edit_page(head: &str, data: &JsonValue, user: &RenderUser) -> bool {
    if !user.rights.iter().any(|r| r == "edit") {
        return false;
    }
    if let Some(meta) = data.get("cw-meta") {
        if meta
            .get("cascade_protected")
            .and_then(|v| v.as_bool())
            .unwrap_or(false)
            && !user.rights.iter().any(|r| r == "editprotected")
        {
            return false;
        }
        if let Some(ns_prot) = meta.get("ns_protection").and_then(|v| v.as_array()) {
            let levels: Vec<String> = ns_prot
                .iter()
                .filter_map(|v| v.as_str().map(str::to_string))
                .collect();
            if !user_satisfies_restrictions(&levels, user) {
                return false;
            }
        }
    }
    let needle = "\"wgRestrictionEdit\":[";
    let Some(start) = head.find(needle).map(|i| i + needle.len()) else {
        return true;
    };
    let Some(end) = head[start..].find(']') else {
        return false;
    };
    let slice = &head[start..start + end];
    if slice.trim().is_empty() {
        return true;
    }
    let levels: Vec<String> = slice
        .split(',')
        .map(|raw| raw.trim().trim_matches('"').to_string())
        .collect();
    user_satisfies_restrictions(&levels, user)
}

fn user_can_move_page(data: &JsonValue, user: &RenderUser) -> bool {
    if !user.rights.iter().any(|r| r == "move") {
        return false;
    }
    if let Some(meta) = data.get("cw-meta") {
        if let Some(move_prot) = meta.get("restriction_move").and_then(|v| v.as_array()) {
            let levels: Vec<String> = move_prot
                .iter()
                .filter_map(|v| v.as_str().map(str::to_string))
                .collect();
            if !user_satisfies_restrictions(&levels, user) {
                return false;
            }
        }
    }
    true
}

fn is_page_edit_protected(head: &str) -> bool {
    let needle = "\"wgRestrictionEdit\":[";
    let Some(start) = head.find(needle).map(|i| i + needle.len()) else {
        return false;
    };
    let Some(end) = head[start..].find(']') else {
        return false;
    };
    !head[start..start + end].trim().is_empty()
}

fn html_escape(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for ch in s.chars() {
        match ch {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            _ => out.push(ch),
        }
    }
    out
}

fn extract_heading_text(div_slice: &str) -> String {
    for tag in ["<h1", "<h2", "<h3", "<h4", "<h5", "<h6"] {
        if let Some(h_start) = div_slice.find(tag) {
            if let Some(open_end) = div_slice[h_start..].find('>') {
                let inner_start = h_start + open_end + 1;
                let close_tag = format!("</{}", &tag[1..]);
                if let Some(close_rel) = div_slice[inner_start..].find(&close_tag) {
                    let raw = &div_slice[inner_start..inner_start + close_rel];
                    let mut text = String::with_capacity(raw.len());
                    let mut in_tag = false;
                    for ch in raw.chars() {
                        match ch {
                            '<' => in_tag = true,
                            '>' => in_tag = false,
                            _ if !in_tag => text.push(ch),
                            _ => {}
                        }
                    }
                    let decoded = text
                        .replace("&amp;", "&")
                        .replace("&lt;", "<")
                        .replace("&gt;", ">")
                        .replace("&quot;", "\"")
                        .replace("&#039;", "'")
                        .replace("&#39;", "'")
                        .replace("&#160;", " ")
                        .replace("&nbsp;", " ");
                    return decoded.split_whitespace().collect::<Vec<_>>().join(" ");
                }
            }
        }
    }
    String::new()
}

fn render_menu_html_item(
    item_id: &str,
    item_class: &str,
    href: &str,
    text: &str,
    icon: Option<&str>,
    extra_attrs: &[(&str, &str)],
) -> String {
    let mut out = String::with_capacity(256);
    out.push_str("<li id=\"");
    out.push_str(&html_escape(item_id));
    out.push_str("\" class=\"");
    out.push_str(&html_escape(item_class));
    out.push_str("\"><a href=\"");
    out.push_str(&html_escape(href));
    out.push('"');
    for &(k, v) in extra_attrs {
        out.push(' ');
        out.push_str(k);
        out.push_str("=\"");
        out.push_str(&html_escape(v));
        out.push('"');
    }
    out.push('>');
    if let Some(ic) = icon {
        if !ic.is_empty() {
            out.push_str("<span class=\"citizen-ui-icon mw-ui-icon-");
            out.push_str(&html_escape(ic));
            out.push_str(" mw-ui-icon-wikimedia-");
            out.push_str(&html_escape(ic));
            out.push_str("\"></span>");
        }
    }
    out.push_str("<span>");
    out.push_str(&html_escape(text));
    out.push_str("</span></a></li>");
    out
}

fn extract_rev_id(head: &str) -> Option<String> {
    let needle = "\"wgRevisionId\":";
    let start = head.find(needle)? + needle.len();
    let digits: String = head[start..].chars().take_while(|c| c.is_ascii_digit()).collect();
    if digits.is_empty() || digits == "0" {
        None
    } else {
        Some(digits)
    }
}

fn inject_section_links(body: &str, uri: &str, templates: &TemplateSet) -> String {
    if !body.contains("<div class=\"mw-heading") || body.contains("mw-editsection") {
        return body.to_string();
    }
    let mut out = String::with_capacity(body.len() + 1024);
    let mut cursor = 0usize;
    let mut section_num = 1usize;
    let marker = "<div class=\"mw-heading ";
    while let Some(rel) = body[cursor..].find(marker) {
        let div_start = cursor + rel;
        let Some(div_end_rel) = body[div_start..].find("</div>") else {
            break;
        };
        let insert_at = div_start + div_end_rel;
        let div_slice = &body[div_start..insert_at];
        // Skip headings from transcluded templates (MediaWiki marks them with sectionnumber T-N).
        if div_slice.contains("data-mw-sectionnumber=\"T-")
            || div_slice.contains("data-mw-sectionnumber='T-")
        {
            out.push_str(&body[cursor..insert_at + "</div>".len()]);
            cursor = insert_at + "</div>".len();
            continue;
        }
        let heading_text = extract_heading_text(div_slice);
        let ve_title = if heading_text.is_empty() {
            "Edit section".to_string()
        } else {
            format!("Edit section: {heading_text}")
        };
        let src_title = if heading_text.is_empty() {
            "Edit source".to_string()
        } else {
            format!("Edit section's source code: {heading_text}")
        };
        out.push_str(&body[cursor..insert_at]);
        let ve_href = format!("{uri}?veaction=edit&section={section_num}");
        let src_href = format!("{uri}?action=edit&section={section_num}");
        let section_data = JsonValue::Object(vec![
            ("class".into(), JsonValue::Str("mw-editsection".into())),
            (
                "array-links".into(),
                JsonValue::Array(vec![
                    JsonValue::Object(vec![
                        ("icon".into(), JsonValue::Str("edit".into())),
                        ("text".into(), JsonValue::Str("edit".into())),
                        ("class".into(), JsonValue::Str("mw-editsection-visualeditor".into())),
                        (
                            "array-attributes".into(),
                            JsonValue::Array(vec![
                                JsonValue::Object(vec![
                                    ("key".into(), JsonValue::Str("href".into())),
                                    ("value".into(), JsonValue::Str(ve_href)),
                                ]),
                                JsonValue::Object(vec![
                                    ("key".into(), JsonValue::Str("title".into())),
                                    ("value".into(), JsonValue::Str(ve_title)),
                                ]),
                            ]),
                        ),
                    ]),
                    JsonValue::Object(vec![
                        ("icon".into(), JsonValue::Str("wikiText".into())),
                        ("text".into(), JsonValue::Str("edit source".into())),
                        ("class".into(), JsonValue::Str(String::new())),
                        (
                            "array-attributes".into(),
                            JsonValue::Array(vec![
                                JsonValue::Object(vec![
                                    ("key".into(), JsonValue::Str("href".into())),
                                    ("value".into(), JsonValue::Str(src_href)),
                                ]),
                                JsonValue::Object(vec![
                                    ("key".into(), JsonValue::Str("title".into())),
                                    ("value".into(), JsonValue::Str(src_title)),
                                ]),
                            ]),
                        ),
                    ]),
                ]),
            ),
        ]);
        if let Ok(rendered) = templates.render("SectionLinks", &section_data) {
            out.push_str(&rendered);
        }
        out.push_str("</div>");
        cursor = insert_at + "</div>".len();
        section_num += 1;
    }
    out.push_str(&body[cursor..]);
    out
}

fn strip_cookie_warning(html: &str) -> String {
    let marker = "<div class=\"mw-cookiewarning-container\">";
    let Some(start) = html.find(marker) else {
        return html.to_string();
    };
    let bytes = html.as_bytes();
    let mut pos = start;
    let mut depth = 0isize;
    while pos < bytes.len() {
        let next_open = html[pos..].find("<div").map(|i| pos + i);
        let next_close = html[pos..].find("</div>").map(|i| pos + i);
        match (next_open, next_close) {
            (Some(o), Some(c)) if o < c => {
                depth += 1;
                pos = o + 4;
            }
            (_, Some(c)) => {
                depth -= 1;
                pos = c + 6;
                if depth == 0 {
                    let mut out = String::with_capacity(html.len() - (pos - start));
                    out.push_str(&html[..start]);
                    out.push_str(&html[pos..]);
                    return out;
                }
            }
            _ => break,
        }
    }
    html.to_string()
}

fn personalize_template_data(
    data: &mut JsonValue,
    uri: &str,
    rev_id: Option<&str>,
    user: &RenderUser,
    can_edit: bool,
    can_move: bool,
    is_protected: bool,
    hide_cookie_warning: bool,
    templates: &TemplateSet,
) {
    let user_url = mw_title_url(&user.name);
    let user_href = format!("/w/User:{user_url}");

    // Strip CookieWarning bar when user already dismissed it (prevents flash on load).
    if hide_cookie_warning {
        if let Some(after) = data.get("html-after-content").and_then(|v| v.as_str()) {
            let cleaned = strip_cookie_warning(after);
            data.set("html-after-content", JsonValue::Str(cleaned));
        }
    }

    // 0. New talk message banner (`html-user-message` in skin.mustache).
    // Echo suppresses the legacy banner when enabled.
    if user.new_talk && !user.has_echo {
        let talk_url = format!("/w/User_talk:{user_url}");
        let msg_html = format!(
            "<div class=\"usermessage\">You have <a href=\"{talk_url}\">new messages</a> (<a href=\"{talk_url}?diff=cur\">last change</a>).</div>"
        );
        data.set("html-user-message", JsonValue::Str(msg_html));
    }

    // 0b. Replace drawer main menu wholesale when PHP captured the signed-in data-main-menu.
    if let Some(sb) = &user.sidebar_data {
        data.set("data-main-menu", sb.clone());
    }

    // 1. Notifications.mustache (`data-notifications`).
    let placeholder_count = (user.unread as usize).min(5);
    let placeholder_rows = vec![JsonValue::Bool(true); placeholder_count];
    data.set(
        "data-notifications",
        JsonValue::Object(vec![
            ("count".into(), JsonValue::Int(user.unread as i64)),
            ("href".into(), JsonValue::Str("/w/Special:Notifications".into())),
            (
                "prefs-href".into(),
                JsonValue::Str("/w/Special:Preferences#mw-prefsection-echo".into()),
            ),
            ("has-unread".into(), JsonValue::Bool(user.unread > 0)),
            ("placeholder-rows".into(), JsonValue::Array(placeholder_rows)),
        ]),
    );

    // 2. UserInfo.mustache (`data-user-info`).
    let display_label = if !user.realname.is_empty() && user.realname != user.name {
        format!("{} ({})", user.realname, user.name)
    } else {
        user.name.clone()
    };
    let user_page_html = render_menu_html_item(
        "pt-userpage-2",
        "mw-list-item",
        &user_href,
        &display_label,
        None,
        &[("title", "Your user page [.]"), ("accesskey", ".")],
    );
    let user_page_menu = JsonValue::Object(vec![
        ("id".into(), JsonValue::Str("citizen-user-menu-userpage".into())),
        ("class".into(), JsonValue::Str(String::new())),
        ("label".into(), JsonValue::Str(String::new())),
        ("array-list-items".into(), JsonValue::Array(Vec::new())),
        ("html-items".into(), JsonValue::Str(user_page_html)),
    ]);

    let mut user_info_entries = vec![("data-user-page".into(), user_page_menu)];
    if !user.group_badges.is_empty() {
        let badge_items: Vec<JsonValue> = user
            .group_badges
            .iter()
            .map(|b| {
                let id = format!("group-{}-member", b.group);
                match &b.href {
                    Some(h) => make_menu_item(
                        &id,
                        "citizen-userInfo-usergroup",
                        Some(make_citizen_link(h, &b.label, None, &[])),
                        "",
                    ),
                    None => make_menu_item(&id, "citizen-userInfo-usergroup", None, &b.label),
                }
            })
            .collect();
        user_info_entries.push((
            "data-user-groups".into(),
            JsonValue::Object(vec![("array-list-items".into(), JsonValue::Array(badge_items))]),
        ));
    }
    if !user.stats.is_empty() {
        let stat_items: Vec<JsonValue> = user
            .stats
            .iter()
            .map(|st| {
                JsonValue::Object(vec![
                    ("label".into(), JsonValue::Str(st.label.clone())),
                    ("value".into(), JsonValue::Str(st.value.clone())),
                ])
            })
            .collect();
        user_info_entries.push((
            "data-user-stats".into(),
            JsonValue::Object(vec![("array-stats-items".into(), JsonValue::Array(stat_items))]),
        ));
    }
    data.set("data-user-info", JsonValue::Object(user_info_entries));

    // 3. Portlets: `data-user-menu`, `data-views` (watchlist star), and `data-actions` (`p-cactions`).
    let page_title = uri.strip_prefix("/w/").unwrap_or("");
    let mut has_action_items = false;
    if let Some(portlets) = data.get_mut("data-portlets") {
        // 3a. Personal tools (`#p-personal` via Menu.mustache).
        // When PHP captured the real post-hook, post-Citizen-decorator user-menu in Redis
        // (`cwrender:menu:$id`), render those exact items verbatim (zero hardcoding of
        // AdminLinks or any other extension's label, icon, or order).
        let personal_html = if !user.user_menu.is_empty() {
            let mut h = String::with_capacity(1024);
            for m in &user.user_menu {
                let mut extra: Vec<(&str, &str)> = Vec::new();
                if m.id == "pt-logout" {
                    extra.push(("data-mw-interface", "1"));
                }
                if let Some(t) = m.title.as_deref() {
                    extra.push(("title", t));
                }
                if let Some(ak) = m.accesskey.as_deref() {
                    extra.push(("accesskey", ak));
                }
                h.push_str(&render_menu_html_item(
                    &m.id,
                    &m.class,
                    &m.href,
                    &m.text,
                    m.icon.as_deref(),
                    &extra,
                ));
            }
            h
        } else {
            let mut h = String::with_capacity(1024);
            h.push_str(&render_menu_html_item(
                "pt-mytalk",
                "mw-list-item",
                &format!("/w/User_talk:{user_url}"),
                "Talk",
                Some("userTalk"),
                &[],
            ));
            h.push_str(&render_menu_html_item(
                "pt-preferences",
                "mw-list-item",
                "/w/Special:Preferences",
                "Preferences",
                Some("settings"),
                &[],
            ));
            h.push_str(&render_menu_html_item(
                "pt-watchlist",
                "mw-list-item",
                "/w/Special:Watchlist",
                "Watchlist",
                Some("watchlist"),
                &[],
            ));
            h.push_str(&render_menu_html_item(
                "pt-mycontris",
                "mw-list-item",
                &format!("/w/Special:Contributions/{user_url}"),
                "Contributions",
                Some("userContributions"),
                &[],
            ));
            if user.rights.iter().any(|r| r == "adminlinks") {
                h.push_str(&render_menu_html_item(
                    "pt-adminlinks",
                    "mw-list-item",
                    "/w/Special:AdminLinks",
                    "Admin links",
                    Some("link"),
                    &[],
                ));
            }
            h.push_str(&render_menu_html_item(
                "pt-logout",
                "mw-list-item",
                "/w/Special:UserLogout",
                "Log out",
                Some("logOut"),
                &[("data-mw-interface", "1")],
            ));
            h
        };
        if let Some(user_menu) = portlets.get_mut("data-user-menu") {
            user_menu.set("class", JsonValue::Str("mw-portlet mw-portlet-personal".into()));
            user_menu.set("is-empty", JsonValue::Bool(false));
            user_menu.set("html-items", JsonValue::Str(personal_html));
            user_menu.set("array-list-items", JsonValue::Array(Vec::new()));
        }

        // 3b. Merged VisualEditor + source-edit button inside `data-views` (`#p-views`).
        if let Some(views) = portlets.get_mut("data-views") {
            if can_edit {
                if let Some(html_items) = views.get("html-items").and_then(|v| v.as_str()) {
                    if let Some(vs_start) = html_items.find("<li id=\"ca-viewsource\"") {
                        if let Some(vs_end_rel) = html_items[vs_start..].find("</li>") {
                            let vs_end = vs_start + vs_end_rel + "</li>".len();
                            let edit_btns = format!(
                                "<li id=\"ca-ve-edit\" class=\"mw-list-item citizen-ve-edit-merged\"><a href=\"{uri}?veaction=edit\" class=\"citizen-cdx-button--size-large cdx-button cdx-button--fake-button cdx-button--fake-button--enabled cdx-button--weight-primary cdx-button--action-progressive\" title=\"Edit this page [v]\" accesskey=\"v\"><span class=\"citizen-ui-icon mw-ui-icon-edit mw-ui-icon-wikimedia-edit\"></span> <span>Edit</span></a></li><li id=\"ca-edit\" class=\"mw-list-item citizen-ve-edit-merged collapsible\"><a href=\"{uri}?action=edit\" class=\"citizen-cdx-button--size-large cdx-button cdx-button--fake-button cdx-button--fake-button--enabled cdx-button--weight-primary cdx-button--action-progressive\" title=\"Edit the source code of this page [e]\" accesskey=\"e\"><span class=\"citizen-ui-icon mw-ui-icon-wikiText mw-ui-icon-wikimedia-wikiText\"></span> <span>Edit source</span></a></li>"
                            );
                            let mut updated = String::with_capacity(html_items.len() + edit_btns.len());
                            updated.push_str(&html_items[..vs_start]);
                            updated.push_str(&edit_btns);
                            updated.push_str(&html_items[vs_end..]);
                            views.set("html-items", JsonValue::Str(updated));
                        }
                    }
                }
            }
        }

        // 3c. `More` dropdown (`#p-cactions`) matching native PHP order, labels & accesskeys:
        //     Delete (^⌥D) -> Move (^⌥M) -> Protect/Change protection (^⌥=) -> Watch/Unwatch (^⌥W).
        let mut actions_html = String::with_capacity(1024);
        if user.rights.iter().any(|r| r == "delete") {
            let delete_href = match rev_id {
                Some(r) => format!("{uri}?action=delete&oldid={r}"),
                None => format!("{uri}?action=delete"),
            };
            actions_html.push_str(&render_menu_html_item(
                "ca-delete",
                "mw-list-item",
                &delete_href,
                "Delete",
                Some("trash"),
                &[("title", "Delete this page [d]"), ("accesskey", "d")],
            ));
        }
        if can_move {
            actions_html.push_str(&render_menu_html_item(
                "ca-move",
                "mw-list-item",
                &format!("/w/Special:MovePage/{page_title}"),
                "Move",
                Some("move"),
                &[("title", "Move this page [m]"), ("accesskey", "m")],
            ));
        }
        if user.rights.iter().any(|r| r == "protect") {
            let (prot_id, prot_action, prot_label, prot_icon, prot_title) = if is_protected {
                (
                    "ca-unprotect",
                    "unprotect",
                    "Change protection",
                    "unLock",
                    "Change protection of this page [=]",
                )
            } else {
                (
                    "ca-protect",
                    "protect",
                    "Protect",
                    "lock",
                    "Protect this page [=]",
                )
            };
            actions_html.push_str(&render_menu_html_item(
                prot_id,
                "mw-list-item",
                &format!("{uri}?action={prot_action}"),
                prot_label,
                Some(prot_icon),
                &[("title", prot_title), ("accesskey", "=")],
            ));
        }
        let is_watched = user.watched.iter().any(|w| w == uri);
        let (watch_id, watch_action, watch_label, watch_icon, watch_title) = if is_watched {
            (
                "ca-unwatch",
                "unwatch",
                "Unwatch",
                "unStar",
                "Remove this page from your watchlist [w]",
            )
        } else {
            (
                "ca-watch",
                "watch",
                "Watch",
                "star",
                "Add this page to your watchlist [w]",
            )
        };
        actions_html.push_str(&render_menu_html_item(
            watch_id,
            "mw-list-item mw-watchlink",
            &format!("{uri}?action={watch_action}"),
            watch_label,
            Some(watch_icon),
            &[
                ("data-mw-interface", "1"),
                ("title", watch_title),
                ("accesskey", "w"),
            ],
        ));
        if !actions_html.is_empty() {
            has_action_items = true;
            if let Some(actions) = portlets.get_mut("data-actions") {
                actions.set("class", JsonValue::Str("mw-portlet mw-portlet-cactions".into()));
                actions.set("is-empty", JsonValue::Bool(false));
                actions.set("html-items", JsonValue::Str(actions_html));
                actions.set("array-list-items", JsonValue::Array(Vec::new()));
            }
        }
    }

    // 3d. Signed-in sticky header puts ca-ve-edit-sticky-header before ca-edit-sticky-header.
    if can_edit {
        if let Some(sh) = data.get_mut("data-sticky-header") {
            if let Some(JsonValue::Array(btns)) = sh.get_mut("array-icon-buttons") {
                let edit_pos = btns
                    .iter()
                    .position(|b| b.get("id").and_then(|v| v.as_str()) == Some("ca-edit-sticky-header"));
                let ve_pos = btns
                    .iter()
                    .position(|b| b.get("id").and_then(|v| v.as_str()) == Some("ca-ve-edit-sticky-header"));
                if let (Some(ep), Some(vp)) = (edit_pos, ve_pos) {
                    if ep < vp {
                        btns.swap(ep, vp);
                    }
                }
            }
        }
    }

    if has_action_items {
        if let Some(page_tools) = data.get_mut("data-page-tools") {
            page_tools.set("is-visible", JsonValue::Bool(true));
            page_tools.set("has-overflow", JsonValue::Bool(true));
        }
    }

    // 4. Section edit links rendered through Citizen's real SectionLinks.mustache when allowed.
    let no_edit_section = data
        .get("cw-meta")
        .and_then(|m| m.get("no_edit_section"))
        .and_then(|v| v.as_bool())
        .unwrap_or(false);
    let is_wikitext = data
        .get("cw-meta")
        .and_then(|m| m.get("is_wikitext"))
        .and_then(|v| v.as_bool())
        .unwrap_or(true);
    if can_edit && !no_edit_section && is_wikitext {
        if let Some(bc) = data.get_mut("data-body-content") {
            if let Some(body) = bc.get("html-body-content").and_then(|v| v.as_str()) {
                let with_links = inject_section_links(body, uri, templates);
                bc.set("html-body-content", JsonValue::Str(with_links));
            }
        }
    }
}

fn personalize_vector22_template_data(
    data: &mut JsonValue,
    vec_snapshot: &JsonValue,
    uri: &str,
    rev_id: Option<&str>,
    user: &RenderUser,
    can_edit: bool,
    can_move: bool,
    is_protected: bool,
    hide_cookie_warning: bool,
    is_legacy: bool,
) {
    if hide_cookie_warning {
        if let Some(after) = data.get("html-after-content").and_then(|v| v.as_str()) {
            let mut cleaned = strip_cookie_warning(after);
            let trimmed = cleaned.trim();
            if let Some(inner) = trimmed
                .strip_prefix("<div id=\"mw-data-after-content\">")
                .or_else(|| trimmed.strip_prefix("<div id='mw-data-after-content'>"))
                .and_then(|s| s.strip_suffix("</div>"))
            {
                if inner.trim().is_empty() {
                    cleaned.clear();
                }
            }
            let final_after = if cleaned.trim().is_empty() {
                String::new()
            } else {
                cleaned
            };
            data.set("html-after-content", JsonValue::Str(final_after));
        }
    }
    // Restore captured post-hook user links, drawer menu, and pinned panel states verbatim.
    for key in [
        "data-vector-user-links",
        "data-main-menu",
        "data-main-menu-dropdown",
        "data-page-tools",
        "data-page-tools-dropdown",
        "data-portlets-main-menu",
    ] {
        if let Some(val) = vec_snapshot.get(key) {
            data.set(key, val.clone());
        }
    }
    if let Some(JsonValue::Object(entries)) = vec_snapshot.get("legacy_portlets") {
        if let Some(portlets) = data.get_mut("data-portlets") {
            for (k, v) in entries {
                portlets.set(k.as_str(), v.clone());
            }
        }
    }
    // Update per-page views (`Edit`, `View source`, `Watch`/`Unwatch`).
    let page_title = uri.strip_prefix("/w/").unwrap_or("");
    let is_watched = user.watched.iter().any(|w| w == uri);
    if let Some(portlets) = data.get_mut("data-portlets") {
        if let Some(views) = portlets.get_mut("data-views") {
            if let Some(html_items) = views.get("html-items").and_then(|v| v.as_str()) {
                let mut updated = html_items.to_string();
                if can_edit {
                    if let Some(vs_start) = updated.find("<li id=\"ca-viewsource\"") {
                        if let Some(vs_end_rel) = updated[vs_start..].find("</li>") {
                            let vs_end = vs_start + vs_end_rel + "</li>".len();
                            let edit_li = format!(
                                "<li id=\"ca-edit\" class=\"mw-list-item\"><a href=\"{uri}?action=edit\" title=\"Edit this page [e]\" accesskey=\"e\"><span>Edit</span></a></li>"
                            );
                            updated.replace_range(vs_start..vs_end, &edit_li);
                        }
                    }
                }
                if !updated.contains("id=\"ca-watch\"") && !updated.contains("id=\"ca-unwatch\"") {
                    let (wid, wact, wlabel, wtitle, wicon) = if is_watched {
                        ("ca-unwatch", "unwatch", "Unwatch", "Remove this page from your watchlist [w]", "unStar")
                    } else {
                        ("ca-watch", "watch", "Watch", "Add this page to your watchlist [w]", "star")
                    };
                    let watch_li = if is_legacy {
                        format!(
                            "<li id=\"{wid}\" class=\"icon mw-list-item mw-watchlink\"><a href=\"{uri}?action={wact}\" data-mw-interface=\"1\" title=\"{wtitle}\" accesskey=\"w\"><span>{wlabel}</span></a></li>"
                        )
                    } else {
                        format!(
                            "<li id=\"{wid}\" class=\"mw-list-item mw-watchlink\"><a href=\"{uri}?action={wact}\" class=\"cdx-button cdx-button--fake-button cdx-button--fake-button--enabled cdx-button--icon-only cdx-button--weight-quiet\" data-mw-interface=\"1\" title=\"{wtitle}\" accesskey=\"w\"><span class=\"mw-ui-icon-{wicon} mw-ui-icon-wikimedia-{wicon} vector-icon\"></span><span>{wlabel}</span></a></li>"
                        )
                    };
                    updated.push_str(&watch_li);
                }
                views.set("html-items", JsonValue::Str(updated));
            }
        }
        // Update per-page actions (`Move`, `Protect`/`Unprotect`, `Delete`).
        let mut actions_html = String::new();
        if can_move {
            actions_html.push_str(&format!(
                "<li id=\"ca-move\" class=\"mw-list-item\"><a href=\"/w/Special:MovePage/{page_title}\" title=\"Move this page [m]\" accesskey=\"m\"><span>Move</span></a></li>"
            ));
        }
        if user.rights.iter().any(|r| r == "protect") {
            let (pid, pact, plabel, ptitle) = if is_protected {
                ("ca-unprotect", "unprotect", "Change protection", "Change protection of this page [=]")
            } else {
                ("ca-protect", "protect", "Protect", "Protect this page [=]")
            };
            actions_html.push_str(&format!(
                "<li id=\"{pid}\" class=\"mw-list-item\"><a href=\"{uri}?action={pact}\" title=\"{ptitle}\" accesskey=\"=\"><span>{plabel}</span></a></li>"
            ));
        }
        if user.rights.iter().any(|r| r == "delete") {
            let del_href = match rev_id {
                Some(r) => format!("{uri}?action=delete&oldid={r}"),
                None => format!("{uri}?action=delete"),
            };
            actions_html.push_str(&format!(
                "<li id=\"ca-delete\" class=\"mw-list-item\"><a href=\"{del_href}\" title=\"Delete this page [d]\" accesskey=\"d\"><span>Delete</span></a></li>"
            ));
        }
        if !actions_html.is_empty() {
            if let Some(actions) = portlets.get_mut("data-actions") {
                if let Some(cls) = actions.get("class").and_then(|v| v.as_str()) {
                    let cleaned = cls
                        .split_whitespace()
                        .filter(|c| *c != "emptyPortlet")
                        .collect::<Vec<_>>()
                        .join(" ");
                    actions.set("class", JsonValue::Str(cleaned));
                }
                actions.set("is-empty", JsonValue::Bool(false));
                actions.set("html-items", JsonValue::Str(actions_html));
                actions.set("array-list-items", JsonValue::Array(Vec::new()));
            }
        }
    }
}

fn personalize_head_rlconf(
    head: &str,
    uri: &str,
    user: &RenderUser,
    can_edit: bool,
) -> Option<String> {
    let wg_name_old = "\"wgUserName\":null";
    let wg_groups_old = "\"wgUserGroups\":[\"*\"]";
    if !head.contains(wg_name_old) || !head.contains(wg_groups_old) {
        return None;
    }
    let user_json = to_json_string(&JsonValue::Str(user.name.clone()));
    let groups_val = JsonValue::Array(
        user.groups
            .iter()
            .map(|g| JsonValue::Str(g.clone()))
            .collect(),
    );
    let groups_json = to_json_string(&groups_val);
    let reg_json = if let Some(ms) = user.registration_ms {
        ms.to_string()
    } else if user.registration.is_empty() {
        "null".to_string()
    } else {
        to_json_string(&JsonValue::Str(user.registration.clone()))
    };
    let mut extra_rl = String::new();
    if let Some(fms) = user.first_registration_ms {
        extra_rl.push_str(&format!(",\"wgUserFirstRegistration\":{fms}"));
    }
    if user.has_centralauth {
        let gg_val = JsonValue::Array(
            user.global_groups
                .iter()
                .map(|g| JsonValue::Str(g.clone()))
                .collect(),
        );
        extra_rl.push_str(&format!(",\"wgGlobalGroups\":{}", to_json_string(&gg_val)));
        extra_rl.push_str(",\"wgUserIsTemp\":false");
    }
    if let Some((ref alert_ts, ref msg_ts)) = user.echo_seen_time {
        extra_rl.push_str(&format!(
            ",\"wgEchoSeenTime\":{{\"alert\":{},\"message\":{}}}",
            to_json_string(&JsonValue::Str(alert_ts.clone())),
            to_json_string(&JsonValue::Str(msg_ts.clone()))
        ));
    }
    if user.has_uls {
        let uls_val = JsonValue::Array(
            user.uls_babel_languages
                .iter()
                .map(|l| JsonValue::Str(l.clone()))
                .collect(),
        );
        extra_rl.push_str(&format!(
            ",\"wgULSBabelLanguages\":{}",
            to_json_string(&uls_val)
        ));
    }
    let editable = if can_edit { "true" } else { "false" };
    let out = head.replacen(
        wg_name_old,
        &format!(
            "\"wgUserName\":{user_json},\"wgUserId\":{},\"wgUserEditCount\":{},\"wgUserRegistration\":{reg_json}{extra_rl}",
            user.id, user.edit_count
        ),
        1,
    );
    let out = if user.has_centralauth {
        out.replacen("\"wgTempUserName\":null,", "", 1)
            .replacen(",\"wgTempUserName\":null", "", 1)
    } else {
        out
    };
    let out = out.replacen(wg_groups_old, &format!("\"wgUserGroups\":{groups_json}"), 1);
    let out = out.replacen(
        "\"wgIsProbablyEditable\":false",
        &format!("\"wgIsProbablyEditable\":{editable}"),
        1,
    );
    let mut out = out.replacen(
        "\"wgRelevantPageIsProbablyEditable\":false",
        &format!("\"wgRelevantPageIsProbablyEditable\":{editable}"),
        1,
    );
    // Add Echo style modules to <link rel="stylesheet"> and RLSTATE when Echo is active.
    if user.has_echo {
        out = out.replacen(
            "ext.CookieWarning.styles%7Cext.uls.pt",
            "ext.CookieWarning.styles%7Cext.echo.styles.alert%2Cbadge%7Cext.uls.pt",
            1,
        );
        out = out.replacen(
            "oojs-ui-core.icons%2Cstyles%7Coojs-ui.styles.indicators",
            "oojs-ui-core.icons%2Cstyles%7Coojs-ui.styles.icons-alerts%2Cindicators",
            1,
        );
        out = out.replacen(
            "\"ext.CookieWarning.styles\":\"ready\"",
            "\"ext.CookieWarning.styles\":\"ready\",\"ext.echo.styles.alert\":\"ready\",\"ext.echo.styles.badge\":\"ready\"",
            1,
        );
        out = out.replacen(
            "\"oojs-ui.styles.indicators\":\"ready\"",
            "\"oojs-ui.styles.icons-alerts\":\"ready\",\"oojs-ui.styles.indicators\":\"ready\"",
            1,
        );
    }
    // Inject <link rel="alternate" type="application/x-wiki" title="Edit" ...> when editable.
    if can_edit && !out.contains("type=\"application/x-wiki\"") {
        let edit_link = format!(
            "<link rel=\"alternate\" type=\"application/x-wiki\" title=\"Edit\" href=\"{uri}?action=edit\">\n"
        );
        if let Some(pos) = out.find("<link rel=\"icon\"") {
            out.insert_str(pos, &edit_link);
        } else if let Some(pos) = out.find("</head>") {
            out.insert_str(pos, &edit_link);
        }
    }
    // Add mw-editable class on <body> when editable.
    if can_edit && !out.contains("mw-editable") {
        if let Some(b_start) = out.find("<body class=\"") {
            let cls_start = b_start + "<body class=\"".len();
            if let Some(cls_end_rel) = out[cls_start..].find('"') {
                out.insert_str(cls_start + cls_end_rel, " mw-editable");
            }
        }
    }
    // Update signed-in ResourceLoader modules (RLPAGEMODULES).
    if let Some(rl_start) = out.find("RLPAGEMODULES=[") {
        let arr_start = rl_start + "RLPAGEMODULES=[".len();
        if let Some(arr_end_rel) = out[arr_start..].find(']') {
            let existing = &out[arr_start..arr_start + arr_end_rel];
            let mut mods: Vec<String> = existing
                .split(',')
                .map(|s| s.trim().trim_matches('"').to_string())
                .filter(|s| !s.is_empty())
                .collect();
            if user.has_echo {
                mods.retain(|m| m != "ext.echo.centralauth");
                for m in ["ext.echo.init", "mediawiki.page.watch.ajax"] {
                    if !mods.iter().any(|x| x == m) {
                        mods.push(m.to_string());
                    }
                }
            } else {
                for m in ["mediawiki.page.watch.ajax", "skins.citizen.notifications"] {
                    if !mods.iter().any(|x| x == m) {
                        mods.push(m.to_string());
                    }
                }
            }
            if user.has_centralauth && !mods.iter().any(|x| x == "ext.centralauth.centralautologin.clearcookie") {
                mods.push("ext.centralauth.centralautologin.clearcookie".to_string());
            }
            if user.rights.iter().any(|r| r == "adminlinks") && !mods.iter().any(|x| x == "ext.adminlinks") {
                mods.push("ext.adminlinks".to_string());
            }
            mods.sort();
            let new_arr = mods
                .iter()
                .map(|m| format!("\"{m}\""))
                .collect::<Vec<_>>()
                .join(",");
            out.replace_range(arr_start..arr_start + arr_end_rel, &new_arr);
        }
    }
    Some(out)
}

struct MustacheBundle {
    head: String,
    tail: String,
    data: JsonValue,
}

fn encode_mustache_bundle(head: &[u8], tail: &[u8], data_json: &[u8], body: &[u8]) -> Vec<u8> {
    let mut out = Vec::with_capacity(20 + head.len() + tail.len() + data_json.len() + body.len());
    out.extend_from_slice(b"CWMB");
    for slice in [head, tail, data_json, body] {
        out.extend_from_slice(&(slice.len() as u32).to_be_bytes());
        out.extend_from_slice(slice);
    }
    out
}

fn decode_mustache_bundle(raw: &[u8]) -> Option<MustacheBundle> {
    if raw.len() < 20 || &raw[..4] != b"CWMB" {
        return None;
    }
    let mut pos = 4usize;
    let mut slices: Vec<&[u8]> = Vec::with_capacity(4);
    for _ in 0..4 {
        if pos + 4 > raw.len() {
            return None;
        }
        let len = u32::from_be_bytes([raw[pos], raw[pos + 1], raw[pos + 2], raw[pos + 3]]) as usize;
        pos += 4;
        if pos + len > raw.len() {
            return None;
        }
        slices.push(&raw[pos..pos + len]);
        pos += len;
    }
    if pos != raw.len() {
        return None;
    }
    let head = std::str::from_utf8(slices[0]).ok()?.to_string();
    let tail = std::str::from_utf8(slices[1]).ok()?.to_string();
    let data_str = std::str::from_utf8(slices[2]).ok()?;
    let body = std::str::from_utf8(slices[3]).ok()?.to_string();
    let mut data = parse_json(data_str).ok()?;
    inject_body_into_data(&mut data, body);
    Some(MustacheBundle { head, tail, data })
}

struct SkinTemplates {
    citizen: TemplateSet,
    vector22: Option<TemplateSet>,
}

impl SkinTemplates {
    fn for_skin(&self, skin: &str) -> Option<&TemplateSet> {
        match skin {
            "vector-2022" | "vector" => self.vector22.as_ref(),
            _ => Some(&self.citizen),
        }
    }

    fn root_template(skin: &str) -> &'static str {
        match skin {
            "vector" => "skin-legacy",
            _ => "skin",
        }
    }

    fn total_len(&self) -> usize {
        self.citizen.len() + self.vector22.as_ref().map(|v| v.len()).unwrap_or(0)
    }
}

fn bundle_skin(data: &JsonValue) -> &str {
    data.get("cw-meta")
        .and_then(|m| m.get("skin"))
        .and_then(|v| v.as_str())
        .unwrap_or("citizen")
}

fn inject_body_into_data(data: &mut JsonValue, body: String) {
    let skin = bundle_skin(data);
    if skin == "vector-2022" || skin == "vector" {
        data.set("html-body-content", JsonValue::Str(body));
        return;
    }
    if let Some(bc) = data.get_mut("data-body-content") {
        bc.set("html-body-content", JsonValue::Str(body));
    } else {
        data.set(
            "data-body-content",
            JsonValue::Object(vec![("html-body-content".into(), JsonValue::Str(body))]),
        );
    }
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
    mustache_renders: u64,
    page_misses: u64,
    page_stores: u64,
    page_purges: u64,
    errors: u64,
}

impl Cache {
    fn format_stat(&self, template_count: usize) -> String {
        let hits = self.public_hits + self.private_hits;
        let misses = self.public_misses + self.private_misses;
        let total = hits + misses;
        let hit_rate = if total == 0 {
            0.0
        } else {
            (hits as f64) * 100.0 / (total as f64)
        };
        format!(
            "hits={} misses={} public_hits={} public_misses={} private_hits={} private_misses={} page_hits={} user_hits={} mustache_renders={} templates={} page_misses={} page_stores={} page_purges={} errors={} hit_rate={:.1}% private_bytes={} private_entries={}\n",
            hits,
            misses,
            self.public_hits,
            self.public_misses,
            self.private_hits,
            self.private_misses,
            self.page_hits,
            self.user_hits,
            self.mustache_renders,
            template_count,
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

fn page_stem(uri: &str) -> String {
    let mut h1: u64 = 0xcbf29ce484222325;
    let mut h2: u64 = 0x84222325cbf29ce4;
    for (i, &b) in uri.as_bytes().iter().enumerate() {
        h1 ^= b as u64;
        h1 = h1.wrapping_mul(0x100000001b3);
        h2 ^= b as u64 ^ (i as u64);
        h2 = h2.wrapping_mul(0x100000001b3);
    }
    format!("{h1:016x}{h2:016x}")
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

fn bundle_path(dir: &Path, host: &str, uri: &str) -> Option<PathBuf> {
    if !valid_host(host) || !valid_article_uri(uri) {
        return None;
    }
    Some(dir.join("pages").join(host).join(format!("{}.cwmb", page_stem(uri))))
}

fn load_with_ttl(path: &Path, ttl: Duration, max_bytes: usize) -> Option<Body> {
    let m = fs::metadata(path).ok()?;
    if m.modified().ok()?.elapsed().ok()? >= ttl || m.len() > max_bytes as u64 || m.len() == 0 {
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
            let ext = p.extension().and_then(|s| s.to_str());
            if ext == Some("html") {
                let _ = fs::remove_file(&p);
                continue;
            }
            if ext != Some("cwmb") {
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
    while total > 192 << 20 || files.len() > 10000 {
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

fn read_part_bounded(s: &mut UnixStream, max_len: usize) -> io::Result<Vec<u8>> {
    let mut size = [0; 4];
    s.read_exact(&mut size)?;
    let len = u32::from_be_bytes(size) as usize;
    if len > max_len {
        return Err(io::ErrorKind::InvalidData.into());
    }
    let mut v = vec![0; len];
    s.read_exact(&mut v)?;
    Ok(v)
}

fn read_part(s: &mut UnixStream) -> io::Result<Vec<u8>> {
    read_part_bounded(s, LIMIT)
}

fn read_short_opt(s: &mut UnixStream, max_len: usize) -> io::Result<String> {
    let mut size = [0; 2];
    s.read_exact(&mut size)?;
    let len = u16::from_be_bytes(size) as usize;
    if len > max_len {
        return Err(io::ErrorKind::InvalidData.into());
    }
    if len == 0 {
        return Ok(String::new());
    }
    let mut v = vec![0; len];
    s.read_exact(&mut v)?;
    String::from_utf8(v).map_err(|_| io::ErrorKind::InvalidData.into())
}

fn read_short(s: &mut UnixStream, max_len: usize) -> io::Result<String> {
    let v = read_short_opt(s, max_len)?;
    if v.is_empty() {
        return Err(io::ErrorKind::InvalidData.into());
    }
    Ok(v)
}

fn serve_unix(
    mut s: UnixStream,
    cache: &Mutex<Cache>,
    dir: &Path,
    skins: &SkinTemplates,
) -> io::Result<()> {
    s.set_read_timeout(Some(Duration::from_secs(3)))?;
    s.set_write_timeout(Some(Duration::from_secs(2)))?;
    let mut tag = [0; 4];
    s.read_exact(&mut tag)?;
    if &tag == b"STAT" {
        let stat = cache.lock().unwrap().format_stat(skins.total_len());
        return s.write_all(stat.as_bytes());
    }
    if &tag == b"HAS " {
        let host = read_short(&mut s, MAX_HOST_LEN)?.to_ascii_lowercase();
        let uri = read_short(&mut s, MAX_URI_LEN)?;
        let fresh = bundle_path(dir, &host, &uri)
            .and_then(|p| fs::metadata(p).ok())
            .and_then(|m| {
                let age = m.modified().ok()?.elapsed().ok()?;
                Some(age < PAGE_TTL && m.len() > 0 && m.len() <= BUNDLE_LIMIT as u64)
            })
            .unwrap_or(false);
        return s.write_all(if fresh { b"1" } else { b"0" });
    }
    if &tag == b"CWM1" {
        let mut mode = [0u8; 1];
        s.read_exact(&mut mode)?;
        let public = match mode[0] {
            b'P' => true,
            b'S' => false,
            _ => return Err(io::ErrorKind::InvalidData.into()),
        };
        let mut key = [0u8; 32];
        s.read_exact(&mut key)?;
        let body_file = file(dir, &key);
        let cached = if public {
            load_with_ttl(&body_file, DAY, LIMIT)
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
        let store_host = read_short_opt(&mut s, MAX_HOST_LEN)?.to_ascii_lowercase();
        let store_uri = read_short_opt(&mut s, MAX_URI_LEN)?;
        let head = read_part(&mut s)?;
        let tail = read_part(&mut s)?;
        let data_json = read_part_bounded(&mut s, BUNDLE_LIMIT)?;

        let head_str = std::str::from_utf8(&head).map_err(|_| io::ErrorKind::InvalidData)?;
        let tail_str = std::str::from_utf8(&tail).map_err(|_| io::ErrorKind::InvalidData)?;
        let data_str = std::str::from_utf8(&data_json).map_err(|_| io::ErrorKind::InvalidData)?;
        let body_str = std::str::from_utf8(&body).map_err(|_| io::ErrorKind::InvalidData)?;

        let mut data = parse_json(data_str).map_err(|_| io::ErrorKind::InvalidData)?;
        inject_body_into_data(&mut data, body_str.to_string());
        let skin_name = bundle_skin(&data);
        let active_tpl = skins
            .for_skin(skin_name)
            .ok_or(io::ErrorKind::InvalidData)?;
        let skin_html = active_tpl
            .render(SkinTemplates::root_template(skin_name), &data)
            .map_err(|_| io::ErrorKind::InvalidData)?;

        let total_len = head_str.len() + skin_html.len() + tail_str.len();
        s.write_all(&(total_len as u32).to_be_bytes())?;
        s.write_all(head_str.as_bytes())?;
        s.write_all(skin_html.as_bytes())?;
        s.write_all(tail_str.as_bytes())?;

        let mut c = cache.lock().unwrap();
        c.mustache_renders += 1;
        if hit {
            if public {
                c.public_hits += 1;
            } else {
                c.private_hits += 1;
            }
        } else if public {
            c.public_misses += 1;
            let tmp = dir.join(".incoming");
            if fs::write(&tmp, body.as_slice())
                .and_then(|_| fs::rename(&tmp, &body_file))
                .is_err()
            {
                c.errors += 1;
                eprintln!("article storage unavailable");
            }
        } else {
            c.private_misses += 1;
            c.insert(key, body.clone());
        }

        if public && !store_host.is_empty() && !store_uri.is_empty() {
            if let Some(bpath) = bundle_path(dir, &store_host, &store_uri) {
                let encoded = encode_mustache_bundle(&head, &tail, &data_json, &body);
                let tmp = dir.join(".bundle-incoming");
                if fs::create_dir_all(bpath.parent().unwrap())
                    .and_then(|_| fs::write(&tmp, &encoded))
                    .and_then(|_| fs::rename(&tmp, &bpath))
                    .is_ok()
                {
                    c.page_stores += 1;
                } else {
                    c.errors += 1;
                }
            }
        }

        let need_prune = (c.public_misses > 0 && c.public_misses % 128 == 0)
            || (c.page_stores > 0 && c.page_stores % 128 == 0);
        if need_prune {
            drop(c);
            if let Err(err) = prune(dir) {
                cache.lock().unwrap().errors += 1;
                eprintln!("cache prune failed: {err}");
            }
        }
        return Ok(());
    }
    if &tag == b"PRGU" {
        let host = read_short(&mut s, MAX_HOST_LEN)?.to_ascii_lowercase();
        let uri = read_short(&mut s, MAX_URI_LEN)?;
        if let Some(p) = bundle_path(dir, &host, &uri) {
            let _ = fs::remove_file(p);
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
        load_with_ttl(&path, DAY, LIMIT)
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
    skins: &SkinTemplates,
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
    let Some(bpath) = bundle_path(dir, &host_lc, uri) else {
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
        let Some(raw_bundle) = load_with_ttl(&bpath, PAGE_TTL, BUNDLE_LIMIT) else {
            cache.lock().unwrap().page_misses += 1;
            return write_http_miss(&mut s, "miss");
        };
        let Some((status, profile_json, menu_json, sidebar_json, vec_json)) = redis_get_quint(
            REDIS_ADDR,
            &format!("recent:{id}"),
            &format!("cwrender:user:{id}"),
            &format!("cwrender:menu:{id}"),
            &format!("cwrender:sidebar:{id}"),
            &format!("cwrender:vec:{id}"),
        ) else {
            return write_http_miss(&mut s, "skip");
        };
        if status != "active" {
            return write_http_miss(&mut s, "skip");
        }
        let Some(mut user) = parse_render_user(&profile_json) else {
            return write_http_miss(&mut s, "skip");
        };
        if let Some(mj) = menu_json {
            user.user_menu = parse_user_menu(&mj);
        }
        if let Some(sj) = sidebar_json {
            user.sidebar_data = parse_json(&sj).ok();
        }
        let Some(mut bundle) = decode_mustache_bundle(&raw_bundle) else {
            return write_http_miss(&mut s, "skip");
        };
        let skin_name = bundle_skin(&bundle.data).to_string();
        let can_edit = user_can_edit_page(&bundle.head, &bundle.data, &user);
        let can_move = user_can_move_page(&bundle.data, &user);
        let is_protected = is_page_edit_protected(&bundle.head);
        let rev_id = extract_rev_id(&bundle.head);
        let Some(head) = personalize_head_rlconf(&bundle.head, uri, &user, can_edit) else {
            return write_http_miss(&mut s, "skip");
        };
        let hide_cookie_warning = user.cookie_dismissed
            || cookie_hdr.contains("cookiewarning_dismissed=");
        let mut head = head;
        let skin_html = if skin_name == "vector-2022" || skin_name == "vector" {
            let Some(vj) = vec_json else {
                return write_http_miss(&mut s, "skip");
            };
            let Ok(vec_snapshot) = parse_json(&vj) else {
                return write_http_miss(&mut s, "skip");
            };
            let Some(vec_tpl) = skins.vector22.as_ref() else {
                return write_http_miss(&mut s, "skip");
            };
            if let Some(hcls) = vec_snapshot.get("html_class").and_then(|v| v.as_str()) {
                if let Some(hstart) = head.find("<html class=\"") {
                    let cstart = hstart + "<html class=\"".len();
                    if let Some(cend_rel) = head[cstart..].find('"') {
                        let existing_cls = head[cstart..cstart + cend_rel].to_string();
                        let mut merged: Vec<String> = hcls
                            .split_whitespace()
                            .map(str::to_string)
                            .collect();
                        for cls in existing_cls.split_whitespace() {
                            if cls.starts_with("skin-") && cls.contains("-clientpref-") {
                                if !merged.iter().any(|c| c == cls) {
                                    merged.push(cls.to_string());
                                }
                            } else if cls == "vector-toc-not-available"
                                && !merged.iter().any(|c| c == cls)
                            {
                                merged.push(cls.to_string());
                            }
                        }
                        merged.sort();
                        merged.dedup();
                        head.replace_range(cstart..cstart + cend_rel, &merged.join(" "));
                    }
                }
            }
            if hide_cookie_warning {
                head = head.replacen("\"ext.CookieWarning\",", "", 1)
                    .replacen(",\"ext.CookieWarning\"", "", 1);
                head = head.replacen(
                    "ext.CookieWarning.styles%7Cmediawiki.widgets.styles%7Coojs-ui-core.icons%2Cstyles%7Coojs-ui.styles.icons-alerts%2Cindicators",
                    "ext.echo.styles.badge%7Coojs-ui.styles.icons-alerts",
                    1,
                );
            }
            if user.has_echo {
                if let Some(ms) = head.find("modules=") {
                    let start = ms + "modules=".len();
                    if let Some(amp_rel) = head[start..].find('&') {
                        let mods_str = &head[start..start + amp_rel];
                        let mut parts: Vec<String> = mods_str
                            .split("%7C")
                            .map(str::to_string)
                            .collect();
                        if !parts.iter().any(|p| p.contains("ext.echo.styles.badge")) {
                            parts.push("ext.echo.styles.badge".to_string());
                        }
                        if !parts.iter().any(|p| p.contains("oojs-ui.styles.icons-alerts")) {
                            if let Some(ind) = parts.iter_mut().find(|p| p == &"oojs-ui.styles.indicators") {
                                *ind = "oojs-ui.styles.icons-alerts%2Cindicators".to_string();
                            } else {
                                parts.push("oojs-ui.styles.icons-alerts".to_string());
                            }
                        }
                        parts.sort();
                        let updated = parts.join("%7C");
                        head.replace_range(start..start + amp_rel, &updated);
                    }
                }
            }
            personalize_vector22_template_data(
                &mut bundle.data,
                &vec_snapshot,
                uri,
                rev_id.as_deref(),
                &user,
                can_edit,
                can_move,
                is_protected,
                hide_cookie_warning,
                skin_name == "vector",
            );
            let Ok(rendered) = vec_tpl.render(SkinTemplates::root_template(&skin_name), &bundle.data) else {
                cache.lock().unwrap().errors += 1;
                return write_http_miss(&mut s, "skip");
            };
            rendered
        } else {
            personalize_template_data(
                &mut bundle.data,
                uri,
                rev_id.as_deref(),
                &user,
                can_edit,
                can_move,
                is_protected,
                hide_cookie_warning,
                &skins.citizen,
            );
            let Ok(rendered) = skins.citizen.render("skin", &bundle.data) else {
                cache.lock().unwrap().errors += 1;
                return write_http_miss(&mut s, "skip");
            };
            rendered
        };
        {
            let mut c = cache.lock().unwrap();
            c.user_hits += 1;
            c.mustache_renders += 1;
        }
        let content_len = head.len() + skin_html.len() + bundle.tail.len();
        let header = format!(
            "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=UTF-8\r\nCache-Control: private, no-store\r\nVary: Accept-Encoding, Accept-Language, Cookie, Authorization\r\nX-Content-Type-Options: nosniff\r\nX-CW-Render: mustache-user\r\nContent-Length: {content_len}\r\nConnection: close\r\n\r\n"
        );
        s.write_all(header.as_bytes())?;
        s.write_all(head.as_bytes())?;
        s.write_all(skin_html.as_bytes())?;
        s.write_all(bundle.tail.as_bytes())?;
        return Ok(());
    }

    // Anonymous hit: render skin.mustache (or skin-legacy.mustache) natively from the cached CWMB bundle!
    if let Some(raw_bundle) = load_with_ttl(&bpath, PAGE_TTL, BUNDLE_LIMIT) {
        if let Some(bundle) = decode_mustache_bundle(&raw_bundle) {
            let skin_name = bundle_skin(&bundle.data);
            if let Some(active_tpl) = skins.for_skin(skin_name) {
                if let Ok(skin_html) = active_tpl.render(SkinTemplates::root_template(skin_name), &bundle.data) {
                    {
                        let mut c = cache.lock().unwrap();
                        c.page_hits += 1;
                        c.mustache_renders += 1;
                    }
                    let content_len = bundle.head.len() + skin_html.len() + bundle.tail.len();
                    let header = format!(
                        "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=UTF-8\r\nCache-Control: s-maxage=900, must-revalidate, max-age=0\r\nVary: Accept-Encoding, Accept-Language, Cookie, Authorization\r\nX-Content-Type-Options: nosniff\r\nX-CW-Render: mustache-anon\r\nContent-Length: {content_len}\r\nConnection: close\r\n\r\n"
                    );
                    s.write_all(header.as_bytes())?;
                    s.write_all(bundle.head.as_bytes())?;
                    s.write_all(skin_html.as_bytes())?;
                    s.write_all(bundle.tail.as_bytes())?;
                    return Ok(());
                }
            }
        }
    }

    cache.lock().unwrap().page_misses += 1;
    write_http_miss(&mut s, "miss")
}

fn write_http_miss(s: &mut TcpStream, reason: &str) -> io::Result<()> {
    let resp = format!(
        "HTTP/1.1 404 Not Found\r\nX-CW-Render: {reason}\r\nCache-Control: private, no-store\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
    );
    s.write_all(resp.as_bytes())
}

fn main() -> io::Result<()> {
    let templates_dir = env::var("CITIZEN_TEMPLATES_DIR")
        .unwrap_or_else(|_| DEFAULT_TEMPLATES_DIR.to_string());
    let citizen = TemplateSet::load_dir(Path::new(&templates_dir))?;
    let vector_dir = env::var("VECTOR_TEMPLATES_DIR")
        .unwrap_or_else(|_| DEFAULT_VECTOR_TEMPLATES_DIR.to_string());
    let vector22 = match TemplateSet::load_dir(Path::new(&vector_dir)) {
        Ok(tpl) => Some(tpl),
        Err(err) => {
            eprintln!("vector-2022 templates unavailable ({vector_dir}): {err}");
            None
        }
    };
    let skins = SkinTemplates { citizen, vector22 };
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
    let skins_ref = &skins;
    let listener = UnixListener::bind(path)?;
    fs::set_permissions(path, fs::Permissions::from_mode(0o660))?;
    let http_listener = TcpListener::bind(HTTP_BIND)?;
    let cache = Mutex::new(Cache::default());
    thread::scope(|scope| {
        for _ in 0..4 {
            scope.spawn(|| {
                for s in listener.incoming().flatten() {
                    if serve_unix(s, &cache, dir, skins_ref).is_err() {
                        cache.lock().unwrap().errors += 1;
                    }
                }
            });
        }
        for _ in 0..4 {
            scope.spawn(|| {
                for s in http_listener.incoming().flatten() {
                    let _ = serve_http(s, &cache, dir, skins_ref, recent_ref);
                }
            });
        }
    });
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn temp_dir(label: &str) -> PathBuf {
        let nanos = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap()
            .as_nanos();
        let dir = std::env::temp_dir().join(format!("cloudwiki-render-{label}-{nanos}"));
        fs::create_dir_all(&dir).unwrap();
        dir
    }

    fn citizen_templates() -> TemplateSet {
        let repo_templates = Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("../../../mediawiki/skins/Citizen/templates");
        TemplateSet::load_dir(&repo_templates).expect("load all 44 Citizen Mustache templates")
    }

    fn sample_citizen_data_json() -> String {
        to_json_string(&JsonValue::Object(vec![
            ("msg-citizen-jumptocontent".into(), JsonValue::Str("Jump to content".into())),
            ("msg-citizen-drawer-toggle".into(), JsonValue::Str("Toggle menu".into())),
            ("msg-citizen-usermenu-toggle".into(), JsonValue::Str("Toggle personal menu".into())),
            ("msg-citizen-search-toggle".into(), JsonValue::Str("Search".into())),
            ("msg-citizen-search-toggle-shortcut".into(), JsonValue::Str("[/]".into())),
            ("msg-citizen-notifications-label".into(), JsonValue::Str("Notifications".into())),
            ("msg-citizen-notifications-title".into(), JsonValue::Str("Notifications".into())),
            ("msg-citizen-notifications-empty".into(), JsonValue::Str("No new notifications.".into())),
            ("msg-citizen-notifications-error".into(), JsonValue::Str("Failed to load.".into())),
            ("msg-citizen-notifications-retry".into(), JsonValue::Str("Retry".into())),
            ("msg-citizen-notifications-see-all".into(), JsonValue::Str("See all".into())),
            ("msg-citizen-notifications-preferences".into(), JsonValue::Str("Notification settings".into())),
            ("msg-citizen-actions-more-toggle".into(), JsonValue::Str("More actions".into())),
            ("msg-citizen-page-aside-label".into(), JsonValue::Str("Page tools".into())),
            ("msg-citizen-jumptotop".into(), JsonValue::Str("Back to top".into())),
            ("msg-toc".into(), JsonValue::Str("Contents".into())),
            ("msg-sitetitle".into(), JsonValue::Str("Meta".into())),
            ("msg-tooltip-p-logo".into(), JsonValue::Str("Visit the main page".into())),
            ("link-mainpage".into(), JsonValue::Str("/".into())),
            ("is-mainpage".into(), JsonValue::Bool(false)),
            ("aside-enabled".into(), JsonValue::Bool(true)),
            ("data-logos".into(), JsonValue::Object(vec![
                ("1x".into(), JsonValue::Str("/logo.png".into())),
                ("icon-home".into(), JsonValue::Str("home".into())),
            ])),
            ("data-page-heading".into(), JsonValue::Object(vec![
                ("html-title-heading".into(), JsonValue::Str("<h1>Terms of Use</h1>".into())),
                ("html-tagline".into(), JsonValue::Str("From Meta".into())),
            ])),
            ("data-page-tools".into(), JsonValue::Object(vec![
                ("is-visible".into(), JsonValue::Bool(true)),
                ("has-overflow".into(), JsonValue::Bool(true)),
                ("is-sharable".into(), JsonValue::Bool(true)),
                ("has-share-panel-markup".into(), JsonValue::Bool(true)),
                ("msg-citizen-share".into(), JsonValue::Str("Share".into())),
                ("data-article-tools".into(), JsonValue::Object(vec![
                    ("id".into(), JsonValue::Str("p-tb".into())),
                    ("class".into(), JsonValue::Str("mw-portlet mw-portlet-tb".into())),
                    ("label".into(), JsonValue::Str("Tools".into())),
                    ("html-items".into(), JsonValue::Str("<li id=\"t-whatlinkshere\"><a href=\"/w/Special:WhatLinksHere/Terms_of_Use\">What links here</a></li>".into())),
                ])),
            ])),
            ("data-page-aside".into(), JsonValue::Object(vec![
                ("has-sticky-panels".into(), JsonValue::Bool(true)),
                ("array-sticky-panels".into(), JsonValue::Array(vec![
                    JsonValue::Object(vec![
                        ("panel-id".into(), JsonValue::Str("toc".into())),
                        ("panel-label".into(), JsonValue::Str("Contents".into())),
                        ("panel-order".into(), JsonValue::Int(1)),
                        ("is-toc".into(), JsonValue::Bool(true)),
                        ("body".into(), JsonValue::Object(vec![
                            ("data-toc".into(), JsonValue::Object(vec![
                                ("citizen-is-collapse-sections-enabled".into(), JsonValue::Bool(true)),
                                ("array-sections".into(), JsonValue::Array(vec![
                                    JsonValue::Object(vec![
                                        ("anchor".into(), JsonValue::Str("Intro".into())),
                                        ("linkAnchor".into(), JsonValue::Str("Intro".into())),
                                        ("toclevel".into(), JsonValue::Int(1)),
                                        ("number".into(), JsonValue::Str("1".into())),
                                        ("line".into(), JsonValue::Str("Introduction".into())),
                                        ("is-top-level-section".into(), JsonValue::Bool(true)),
                                        ("is-parent-section".into(), JsonValue::Bool(true)),
                                        ("citizen-button-label".into(), JsonValue::Str("Toggle Introduction".into())),
                                        ("array-sections".into(), JsonValue::Array(vec![
                                            JsonValue::Object(vec![
                                                ("anchor".into(), JsonValue::Str("Scope".into())),
                                                ("linkAnchor".into(), JsonValue::Str("Scope".into())),
                                                ("toclevel".into(), JsonValue::Int(2)),
                                                ("number".into(), JsonValue::Str("1.1".into())),
                                                ("line".into(), JsonValue::Str("Scope".into())),
                                                ("array-sections".into(), JsonValue::Array(vec![])),
                                            ]),
                                        ])),
                                    ]),
                                ])),
                            ])),
                        ])),
                    ]),
                ])),
            ])),
            ("data-user-info".into(), JsonValue::Object(vec![
                ("title".into(), JsonValue::Str("Not logged in".into())),
                ("text".into(), JsonValue::Str("Temporary account notice.".into())),
            ])),
            ("data-portlets".into(), JsonValue::Object(vec![
                ("data-user-menu".into(), JsonValue::Object(vec![
                    ("id".into(), JsonValue::Str("p-personal".into())),
                    ("class".into(), JsonValue::Str("mw-portlet mw-portlet-personal".into())),
                    ("label".into(), JsonValue::Str("Personal tools".into())),
                    ("html-items".into(), JsonValue::Str("<li id=\"pt-login\"><a href=\"/w/Special:UserLogin\">Log in</a></li>".into())),
                ])),
                ("data-views".into(), JsonValue::Object(vec![
                    ("id".into(), JsonValue::Str("p-views".into())),
                    ("class".into(), JsonValue::Str("mw-portlet mw-portlet-views".into())),
                    ("label".into(), JsonValue::Str("Views".into())),
                    ("html-items".into(), JsonValue::Str("<li id=\"ca-view\"><a href=\"/w/Terms_of_Use\">Read</a></li><li id=\"ca-viewsource\" class=\"mw-list-item\"><a href=\"/w/Terms_of_Use?action=edit\">View source</a></li>".into())),
                ])),
                ("data-actions".into(), JsonValue::Object(vec![
                    ("id".into(), JsonValue::Str("p-cactions".into())),
                    ("class".into(), JsonValue::Str("mw-portlet mw-portlet-cactions emptyPortlet".into())),
                    ("label".into(), JsonValue::Str("More".into())),
                    ("html-items".into(), JsonValue::Str(String::new())),
                ])),
            ])),
            ("data-footer".into(), JsonValue::Object(vec![
                ("msg-citizen-footer-desc".into(), JsonValue::Str("Community wiki".into())),
                ("msg-citizen-footer-tagline".into(), JsonValue::Str("Hosted on CloudWiki".into())),
            ])),
            ("data-sticky-header".into(), JsonValue::Object(vec![
                ("html-title".into(), JsonValue::Str("Terms of Use".into())),
                ("html-sticky-header-tagline".into(), JsonValue::Str("From Meta".into())),
            ])),
        ]))
    }

    #[test]
    fn real_citizen_skin_mustache_renders_anon_and_personalized_in_rust() {
        let templates = citizen_templates();
        assert_eq!(templates.len(), 44);

        let dir = temp_dir("cwm1");
        let cache = Mutex::new(Cache::default());
        let key = [9u8; 32];
        let head = b"<!DOCTYPE html><html><head><script>RLCONF={\"wgUserName\":null,\"wgUserGroups\":[\"*\"],\"wgRestrictionEdit\":[\"sysop\"]};RLPAGEMODULES=[\"site\"];</script></head><body>";
        let tail = b"</body></html>";
        let body = b"<section class=\"citizen-section\"><div class=\"mw-heading mw-heading2\"><h2 id=\"Intro\">Intro</h2></div><div class=\"mw-heading mw-heading2\" data-mw-sectionnumber=\"T-1\"><h2 id=\"Trans\">Trans</h2></div><p>Hello Mustache from Rust!</p></section>";
        let data_json = sample_citizen_data_json();

        // 1. Send CWM1 over Unix socket: Rust executes skin.mustache + all 43 partials and stores CWMB bundle!
        let (mut client, server) = UnixStream::pair().unwrap();
        let dir_buf = dir.to_path_buf();
        let assembled = thread::scope(|scope| {
            let h = scope.spawn(|| serve_unix(server, &cache, &dir_buf, &templates));
            client.write_all(b"CWM1P").unwrap();
            client.write_all(&key).unwrap();
            let mut st = [0u8; 1];
            client.read_exact(&mut st).unwrap();
            assert_eq!(st[0], b'M');
            client.write_all(&(body.len() as u32).to_be_bytes()).unwrap();
            client.write_all(body).unwrap();
            let host = "meta.nozomi.wiki";
            let uri = "/w/Terms_of_Use";
            client.write_all(&(host.len() as u16).to_be_bytes()).unwrap();
            client.write_all(host.as_bytes()).unwrap();
            client.write_all(&(uri.len() as u16).to_be_bytes()).unwrap();
            client.write_all(uri.as_bytes()).unwrap();
            for slice in [head.as_slice(), tail.as_slice(), data_json.as_bytes()] {
                client.write_all(&(slice.len() as u32).to_be_bytes()).unwrap();
                client.write_all(slice).unwrap();
            }
            let mut rlen = [0u8; 4];
            client.read_exact(&mut rlen).unwrap();
            let mut out = vec![0u8; u32::from_be_bytes(rlen) as usize];
            client.read_exact(&mut out).unwrap();
            h.join().unwrap().unwrap();
            String::from_utf8(out).unwrap()
        });

        // Verify recursive TOC partials, parent stack lookup (panel-label), Header, UserInfo, Footer, StickyHeader!
        assert!(assembled.contains("Hello Mustache from Rust!"));
        assert!(assembled.contains("id=\"citizen-toc\""));
        assert!(assembled.contains("id=\"toc-Intro\""));
        assert!(assembled.contains("id=\"toc-Scope\"")); // recursive TableOfContents__line!
        assert!(assembled.contains(">Contents</div>")); // parent stack lookup {{panel-label}}!
        assert!(assembled.contains("<div>Not logged in</div>"));
        assert!(!assembled.contains("citizen-notifications-dropdown")); // null for anon!

        // 2. Serve anonymous HTTP hit -> re-executes skin.mustache in Rust (`X-CW-Render: mustache-anon`).
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let addr = listener.local_addr().unwrap();
        let dir_buf = dir.to_path_buf();
        let anon_http = thread::scope(|scope| {
            let h = scope.spawn(|| {
                let (conn, _) = listener.accept().unwrap();
                serve_http(conn, &cache, &dir_buf, &templates, None).unwrap();
            });
            let mut c = TcpStream::connect(addr).unwrap();
            c.write_all(b"GET /w/Terms_of_Use HTTP/1.1\r\nHost: meta.nozomi.wiki\r\n\r\n")
                .unwrap();
            let mut s = String::new();
            c.read_to_string(&mut s).unwrap();
            h.join().unwrap();
            s
        });
        assert!(anon_http.contains("X-CW-Render: mustache-anon\r\n"));
        assert!(anon_http.contains("Hello Mustache from Rust!"));

        // 3. Mutate data tree for a signed-in user and execute Citizen's real Notifications.mustache,
        //    UserInfo.mustache, Menu.mustache, MenuListItem.mustache, Link.mustache, and Icon.mustache!
        let profile = "{\"id\":42,\"u\":\"Alice\",\"realname\":\"Alice Liddell\",\"edit_count\":128,\"registration\":\"20260101000000\",\"new_talk\":true,\"custom_assets\":false,\"groups\":[\"*\",\"user\",\"sysop\"],\"group_badges\":[{\"group\":\"sysop\",\"label\":\"Administrator\",\"href\":\"/w/Project:Administrators\"}],\"stats\":[{\"label\":\"Edits\",\"value\":\"128\"}],\"rights\":[\"edit\",\"editprotected\",\"move\",\"protect\",\"delete\",\"purge\",\"adminlinks\"],\"unread\":3,\"watched\":[\"/w/Terms_of_Use\"],\"skin\":\"citizen\",\"lang\":\"en\",\"blocked\":false}";
        let user = parse_render_user(profile).unwrap();
        let raw_bundle = fs::read(bundle_path(&dir, "meta.nozomi.wiki", "/w/Terms_of_Use").unwrap()).unwrap();
        let mut bundle = decode_mustache_bundle(&raw_bundle).unwrap();
        let can_edit = user_can_edit_page(&bundle.head, &bundle.data, &user);
        let can_move = user_can_move_page(&bundle.data, &user);
        let p_head = personalize_head_rlconf(&bundle.head, &user, can_edit).unwrap();
        assert!(can_edit && can_move);
        let is_protected = is_page_edit_protected(&bundle.head);
        assert!(is_protected);
        personalize_template_data(&mut bundle.data, "/w/Terms_of_Use", &user, can_edit, can_move, is_protected, true, &templates);
        let p_skin = templates.render("skin", &bundle.data).unwrap();
        let p_full = format!("{p_head}{p_skin}{}", bundle.tail);

        assert!(p_full.contains("\"wgUserName\":\"Alice\",\"wgUserId\":42,\"wgUserEditCount\":128"));
        assert!(p_full.contains("class=\"usermessage\""));
        assert!(p_full.contains("id=\"ca-purge\""));
        // Custom CSS/JS users must fall back to PHP (`None`).
        assert!(parse_render_user("{\"id\":42,\"u\":\"Alice\",\"custom_assets\":true,\"groups\":[\"*\"],\"skin\":\"citizen\",\"lang\":\"en\",\"blocked\":false}").is_none());
        assert!(p_full.contains("id=\"ca-ve-edit\""));
        assert!(p_full.contains("citizen-ve-edit-merged"));
        assert!(p_full.contains("id=\"ca-edit\""));
        assert!(!p_full.contains("id=\"ca-viewsource\""));
        assert!(p_full.contains("Change protection"));
        assert!(p_full.contains("accesskey=\"d\""));
        assert!(p_full.contains("accesskey=\"m\""));
        assert!(p_full.contains("accesskey=\"=\""));
        assert!(p_full.contains("accesskey=\"w\""));
        // Verify exact order in p-cactions: delete -> move -> protect -> unwatch!
        let pos_del = p_full.find("id=\"ca-delete\"").unwrap();
        let pos_mov = p_full.find("id=\"ca-move\"").unwrap();
        let pos_pro = p_full.find("id=\"ca-protect\"").unwrap();
        let pos_wat = p_full.find("id=\"ca-unwatch\"").unwrap();
        assert!(pos_del < pos_mov && pos_mov < pos_pro && pos_pro < pos_wat);
        // Verify SectionLinks.mustache rendered on non-transcluded heading only, and no inherited mw-editsection on edit source <a>!
        assert_eq!(p_full.matches("class=\"mw-editsection\"").count(), 1);
        assert!(p_full.contains("veaction=edit&amp;section=1"));
        assert!(p_full.contains("action=edit&amp;section=1"));
        assert!(!p_full.contains("cdx-button--icon-only mw-editsection\""));
        assert!(p_full.contains("id=\"pt-adminlinks\""));
        assert!(p_full.contains("mediawiki.page.watch.ajax"));
        assert!(p_full.contains("skins.citizen.notifications"));
        // Non-admin on sysop-protected page must stay on View source.
        let basic_user = parse_render_user("{\"id\":43,\"u\":\"Bob\",\"groups\":[\"*\",\"user\"],\"rights\":[\"edit\"],\"skin\":\"citizen\",\"lang\":\"en\",\"blocked\":false}").unwrap();
        assert!(!user_can_edit_page(&bundle.head, &bundle.data, &basic_user));
        // Real Notifications.mustache output!
        assert!(p_full.contains("id=\"citizen-notifications-dropdown__card\""));
        assert!(p_full.contains("data-counter-text=\"3\""));
        assert_eq!(p_full.matches("citizen-notifications__placeholder-item").count(), 3);
        // Real UserInfo.mustache output!
        assert!(p_full.contains("Alice Liddell (Alice)"));
        assert!(p_full.contains("id=\"group-sysop-member\""));
        assert!(p_full.contains(">Administrator</span>"));
        assert!(p_full.contains("citizen-userInfo-stats-item-value\">128</div>"));
        // Real Menu.mustache + Link.mustache + Icon.mustache output!
        assert!(p_full.contains("id=\"pt-logout\""));
        assert!(p_full.contains("mw-ui-icon-wikimedia-logOut"));
        assert!(p_full.contains("id=\"ca-unwatch\""));
        assert!(p_full.contains("mw-ui-icon-wikimedia-unStar"));
        assert!(p_full.contains("id=\"ca-move\""));
        assert!(p_full.contains("id=\"ca-protect\""));
        assert!(p_full.contains("id=\"ca-delete\""));
        assert!(!p_full.contains("emptyPortlet"));
        assert!(!p_full.contains("Not logged in"));

        let _ = fs::remove_dir_all(&dir);
    }

    #[test]
    fn hmac_and_standalone_mustache_edge_cases() {
        assert_eq!(
            hmac_sha256_hex(b"Jefe", b"what do ya want for nothing?"),
            "5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843"
        );
        let cleaned = strip_cookie_warning(
            "<div id='mw-data-after-content'><div class=\"mw-cookiewarning-container\"><div class=\"mw-cookiewarning-text\"><span>Cookies</span></div><form><div class='btn'><button>OK</button></div></form></div><p>keep</p></div>",
        );
        assert!(!cleaned.contains("mw-cookiewarning-container"));
        assert!(cleaned.contains("<p>keep</p>"));
        // Inline tag followed by space + section tag on same line must NOT strip inline space.
        let ts = TemplateSet::from_pairs(&[(
            "skin",
            "class=\"a {{x}} {{#flag}}b{{/flag}}\"\n\t{{#flag}}\n\t<p>ok</p>\n\t{{/flag}}\n",
        )])
        .unwrap();
        let data = parse_json("{\"x\":\"one\",\"flag\":true}").unwrap();
        let rendered = ts.render("skin", &data).unwrap();
        assert_eq!(rendered, "class=\"a one b\"\n\t<p>ok</p>\n");
    }
}
