// Local-only Citizen assembly. No response headers, identities, or cookies in storage.
use std::{
    collections::{HashMap, VecDeque},
    fs,
    io::{self, Read, Write},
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
            "hits={} misses={} public_hits={} public_misses={} private_hits={} private_misses={} errors={} hit_rate={:.1}% private_bytes={} private_entries={}\n",
            hits,
            misses,
            self.public_hits,
            self.public_misses,
            self.private_hits,
            self.private_misses,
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
    dir.join(key.iter().map(|b| format!("{b:02x}")).collect::<String>())
}
fn load(path: &Path) -> Option<Body> {
    let m = fs::metadata(path).ok()?;
    if m.modified().ok()?.elapsed().ok()? >= DAY || m.len() > LIMIT as u64 || m.len() == 0 {
        return None;
    }
    let b = fs::read(path).ok()?;
    (b.len() == m.len() as usize).then(|| Arc::new(b))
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
fn serve(mut s: UnixStream, cache: &Mutex<Cache>, dir: &Path) -> io::Result<()> {
    s.set_read_timeout(Some(Duration::from_secs(3)))?;
    s.set_write_timeout(Some(Duration::from_secs(1)))?;
    let mut tag = [0; 4];
    s.read_exact(&mut tag)?;
    if &tag == b"STAT" {
        let stat = cache.lock().unwrap().format_stat();
        return s.write_all(stat.as_bytes());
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
        load(&path)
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
fn main() -> io::Result<()> {
    let dir = Path::new("/var/cache/cloudwiki-render");
    prune(dir)?;
    let path = "/run/cloudwiki-render/assemble.sock";
    if Path::new(path).exists() {
        fs::remove_file(path)?;
    }
    let listener = UnixListener::bind(path)?;
    fs::set_permissions(path, fs::Permissions::from_mode(0o660))?;
    let cache = Mutex::new(Cache::default());
    thread::scope(|scope| {
        for _ in 0..4 {
            scope.spawn(|| {
                for s in listener.incoming().flatten() {
                    if serve(s, &cache, dir).is_err() {
                        cache.lock().unwrap().errors += 1;
                    }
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
            let h = scope.spawn(move || serve(server, cache, &dir_buf));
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
        assert!(stat.starts_with("hits=2 misses=3 public_hits=1 public_misses=1 private_hits=1 private_misses=2 errors=0 hit_rate=40.0% "));
        assert!(stat.contains("private_entries=2\n"));
        let _ = fs::remove_dir_all(&dir);
    }

    #[test]
    fn stat_is_single_line_and_bad_tag_fails_cleanly() {
        let dir = temp_dir("err");
        let cache = Mutex::new(Cache::default());

        let (mut client, server) = UnixStream::pair().unwrap();
        let res = thread::scope(|scope| {
            let h = scope.spawn(|| serve(server, &cache, &dir));
            client.write_all(b"NOPE").unwrap();
            h.join().unwrap()
        });
        assert!(res.is_err());

        let (mut client, server) = UnixStream::pair().unwrap();
        let mut buf = vec![0u8; 1024];
        let n = thread::scope(|scope| {
            let h = scope.spawn(|| serve(server, &cache, &dir));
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
