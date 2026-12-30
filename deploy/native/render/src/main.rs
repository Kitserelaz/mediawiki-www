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
    time::{Duration, Instant},
};

const LIMIT: usize = 2 << 20;
const RAM: usize = 16 << 20;
const DAY: Duration = Duration::from_secs(86400);
const PAGE_TTL: Duration = Duration::from_secs(900);
const HTTP_BIND: &str = "127.0.0.1:8931";
const MAX_HOST_LEN: usize = 253;
const MAX_URI_LEN: usize = 2048;

type Key = [u8; 32];
type Body = Arc<Vec<u8>>;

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
            "hits={} misses={} public_hits={} public_misses={} private_hits={} private_misses={} page_hits={} page_misses={} page_stores={} page_purges={} errors={} hit_rate={:.1}% private_bytes={} private_entries={}\n",
            hits,
            misses,
            self.public_hits,
            self.public_misses,
            self.private_hits,
            self.private_misses,
            self.page_hits,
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

fn serve_http(mut s: TcpStream, cache: &Mutex<Cache>, dir: &Path) -> io::Result<()> {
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
    for line in lines {
        if line.is_empty() {
            break;
        }
        let Some((name, val)) = line.split_once(':') else {
            continue;
        };
        let name = name.trim();
        let val = val.trim();
        if name.eq_ignore_ascii_case("cookie") || name.eq_ignore_ascii_case("authorization") {
            return write_http_miss(&mut s, "skip");
        }
        if name.eq_ignore_ascii_case("host") {
            host = val.split(':').next().unwrap_or("");
        }
    }
    let host_lc = host.to_ascii_lowercase();
    let Some(path) = page_path(dir, &host_lc, uri) else {
        return write_http_miss(&mut s, "skip");
    };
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
                    let _ = serve_http(s, &cache, dir);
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
                serve_http(conn, cache, &dir_buf).unwrap();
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
        assert!(stat.contains("page_hits=1 page_misses=3 page_stores=2 page_purges=2 "));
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
