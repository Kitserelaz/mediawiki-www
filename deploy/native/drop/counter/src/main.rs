use axum::{
    Router,
    extract::State,
    http::{HeaderMap, HeaderValue, StatusCode},
    routing::get,
};
use hmac::{Hmac, Mac};
use redis::{AsyncCommands, Script, aio::ConnectionManager};
use sha2::{Digest, Sha256};
use std::{
    env, fs,
    net::IpAddr,
    path::PathBuf,
    sync::Arc,
    time::{Duration, SystemTime, UNIX_EPOCH},
};
use tokio::{net::TcpListener, time::timeout};

struct Counter {
    db: ConnectionManager,
    window: Script,
    signing_key: [u8; 32],
}

fn client_key(address: IpAddr) -> String {
    let digest = match address.to_canonical() {
        IpAddr::V4(ip) => Sha256::digest(ip.octets()),
        IpAddr::V6(ip) => Sha256::digest(ip.octets()),
    };
    format!("hour:{digest:x}")
}

async fn count(State(counter): State<Arc<Counter>>, headers: HeaderMap) -> (StatusCode, HeaderMap) {
    let mut response = HeaderMap::new();
    let Some(ip) = headers
        .get("x-real-ip")
        .and_then(|v| v.to_str().ok())
        .and_then(|ip| ip.parse().ok())
    else {
        return (StatusCode::BAD_REQUEST, response);
    };
    let mut db = counter.db.clone();
    let mut request = counter.window.prepare_invoke();
    request
        .key(client_key(ip))
        .arg(hex::encode(rand::random::<[u8; 10]>()));
    let result = timeout(
        Duration::from_millis(400),
        request.invoke_async::<u64>(&mut db),
    )
    .await;
    match result {
        Ok(Ok(0)) => {}
        Ok(Ok(retry)) => {
            response.insert("x-cw-over", HeaderValue::from_static("yes"));
            response.insert("x-cw-retry", HeaderValue::from(retry));
        }
        _ => {
            // Keep wiki reads available if the rolling counter is unavailable.
            static LAST_ERROR: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(0);
            use std::sync::atomic::Ordering::Relaxed;
            let now = unix_time();
            let last = LAST_ERROR.load(Relaxed);
            if now.saturating_sub(last) >= 30
                && LAST_ERROR
                    .compare_exchange(last, now, Relaxed, Relaxed)
                    .is_ok()
            {
                eprintln!("Rate Redis unavailable, allowing requests");
            }
        }
    }
    (StatusCode::NO_CONTENT, response)
}

fn unix_time() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .unwrap_or_default()
        .as_secs()
}

fn grant_id<'a>(token: &'a str, host: &str, key: &[u8; 32], now: u64) -> Option<&'a str> {
    let (payload, signature) = token.rsplit_once('.')?;
    let (expires, id) = payload.split_once('.')?;
    let expiry = expires.parse::<u64>().ok()?;
    if expiry <= now
        || expiry > now + 300
        || host.is_empty()
        || id.len() != 64
        || !id.bytes().all(|b| b.is_ascii_hexdigit())
        || signature.len() != 64
    {
        return None;
    }
    let mut mac = Hmac::<Sha256>::new_from_slice(key).ok()?;
    mac.update(format!("recent-v1\n{}\n{payload}", host.to_ascii_lowercase()).as_bytes());
    mac.verify_slice(&hex::decode(signature).ok()?).ok()?;
    Some(id)
}

async fn verify(
    State(counter): State<Arc<Counter>>,
    headers: HeaderMap,
) -> (StatusCode, HeaderMap) {
    let mut response = HeaderMap::new();
    let value = |name: &str| {
        headers
            .get(name)
            .and_then(|v| v.to_str().ok())
            .unwrap_or("")
    };
    if let Some(id) = grant_id(
        value("x-cw-grant"),
        value("host"),
        &counter.signing_key,
        unix_time(),
    ) {
        let mut db = counter.db.clone();
        let active = db.get::<_, Option<String>>(format!("recent:{id}"));
        if let Ok(Ok(Some(marker))) = timeout(Duration::from_millis(150), active).await
            && marker == "active"
        {
            response.insert("x-cw-verified", HeaderValue::from_static("yes"));
        }
    }
    (StatusCode::NO_CONTENT, response)
}

#[tokio::main(flavor = "current_thread")]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    let credentials =
        PathBuf::from(env::var_os("CREDENTIALS_DIRECTORY").ok_or("missing credentials")?);
    let signing_key = fs::read(credentials.join("recent-key"))?
        .try_into()
        .map_err(|_| "invalid signing key length")?;
    let port = env::var("CW_RATE_PORT")
        .unwrap_or_else(|_| "8925".into())
        .parse::<u16>()?;
    let redis_port = env::var("CW_RATE_REDIS_PORT")
        .unwrap_or_else(|_| "16381".into())
        .parse::<u16>()?;
    let client = redis::Client::open(format!("redis://127.0.0.1:{redis_port}/"))?;
    let counter = Counter {
        db: client.get_connection_manager().await?,
        window: Script::new(include_str!("window.lua")),
        signing_key,
    };
    let app = Router::new()
        .route("/.within.website/x/cmd/anubis/api/check", get(count))
        .route("/check", get(verify))
        .with_state(Arc::new(counter));
    axum::serve(TcpListener::bind(("127.0.0.1", port)).await?, app).await?;
    Ok(())
}
