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
    hits: u64,
    misses: u64,
}
impl Cache {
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
        let c = cache.lock().unwrap();
        return writeln!(
            s,
            "hits={} misses={} private_bytes={}",
            c.hits, c.misses, c.bytes
        );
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
        c.hits += 1;
    } else {
        c.misses += 1;
        if public {
            // The mutex serializes writers. Readers see only complete artifacts.
            let tmp = dir.join(".incoming");
            if fs::write(&tmp, body.as_slice())
                .and_then(|_| fs::rename(&tmp, &path))
                .is_err()
            {
                eprintln!("article storage unavailable");
            }
            if c.misses % 128 == 0 {
                drop(c);
                prune(dir)?;
            }
        } else {
            c.insert(key, body);
        }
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
                    let _ = serve(s, &cache, dir);
                }
            });
        }
    });
    Ok(())
}
