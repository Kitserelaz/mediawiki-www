#!/bin/bash
set -eu
cd "$(dirname "$0")"
stage=$(mktemp -d)
pids=()
trap 'kill "${pids[@]}" 2>/dev/null || true; wait || true; rm -rf -- "$stage"' EXIT
for port in 18940 18941 18942 18943 18944 18945 18951 18952 18953; do
    if ss -H -ltn "sport = :$port" | grep -q .; then exit 1; fi
done
bash pressure-policy.sh "$stage"
cp pressure.py page_policy.py "$stage/"
for f in pressure*.caddy; do
    sed 's/:894/:1894/g;s/:8928/:18945/g;s/:8925/:18945/g;s/:8923/:18945/g' "$f" > "$stage/$f"
done
cd "$stage"
export XDG_CONFIG_HOME=$PWD/conf XDG_DATA_HOME=$PWD/data
cat >Caddyfile <<'EOF'
{
 admin off
 auto_https off
}
http://:18944 {
 bind 127.0.0.1
 route {
  import pressure.caddy
  respond 204
 }
}
http://:18945 {
 bind 127.0.0.1
 @good header X-CW-Grant testvalid
 header @good X-CW-Verified yes
 respond 204
}
EOF
python3 -B - <<'PY' &
from pathlib import Path
import page_policy
page_policy.PAGES = Path('pages.json')
page_policy.CRAWLERS = Path('recent-changes.yaml')
from pressure import Pressure, application, web
p=Pressure()
for i in range(5):
    p.sample(i,11)
assert p.level(4)==0
p.sample(5,11)
assert p.level(5)==2
p.sample(6,10)
assert p.level(6)==0
p.hits.extend([1]*1500)
assert p.level(60)==3 and p.level(61)==0
app=application(18946)  # No production Redis.
app.cleanup_ctx.clear()
web.run_app(app,host='127.0.0.1',port=18940,access_log=None)
PY
counter=$!
pids+=("$counter")
for level in 1 2 3; do
    /usr/local/libexec/cloudwiki-anubis -bind "127.0.0.1:1894$level" -metrics-bind "127.0.0.1:1895$level" -target= -base-prefix "/.within.website/cw-pressure$level" -cookie-prefix "cw-pressure$level" -cookie-expiration-time 10m -dynamic-cookie-suffix=false -policy-fname "$PWD/pressure$level.yaml" -slog-level WARN &
    pids+=("$!")
done
caddy run --config Caddyfile >log 2>&1 &
pids+=("$!")
sleep 2
kill -0 "$!" || { tail -10 log; exit 1; }
python3 - <<'PY'
import http.client,json,re
c=http.client.HTTPConnection('127.0.0.1',18944,timeout=3)
def check(path='/wiki/A',code=204,method='GET',cookie='',host='wiki.test'):
    c.request(method,path,headers={'Host':host,'X-CW-Verified':'yes','X-CW-Level':'3','Cookie':cookie,'User-Agent':'Browser'})
    r=c.getresponse()
    body=r.read()
    assert r.status==code,(path,r.status,code,body[:90])
    if code==429:
        assert r.getheader('Retry-After')=='60' and r.getheader('Cache-Control')=='private, no-store',r.getheaders()
    return body
check('/skins/test.css')
for i in range(600):
    check('/api.php' if i%2 else '/wiki/Test',host='other.test')
for level in (1,2,3):
    body=check('/wiki/Test',429,cookie='__Host-cw-verified=bad')
    data=json.loads(re.search(b'id="anubis_challenge"[^>]*>([^<]*)',body)[1])
    assert data['challenge']['difficulty']==level,data.keys()
    check(f'/.within.website/cw-pressure{level}/.within.website/x/cmd/anubis/static/js/main.mjs',200)
    print('verified tier',level)
    if level<3:
        for _ in range(299): check('/load.php')
check('/index.php',429,'HEAD')
check('/w/index.php?title=Example',429)
check('/wiki/A',cookie='__Host-cw-verified=testvalid')
check('/index.php',method='POST')
check('/w/api.php')
check('/1/wiki/Test',host='auth.nozomi.wiki')
PY
kill "$counter"; wait "$counter" || true
test "$(curl -sS -o /dev/null -w '%{http_code}' http://127.0.0.1:18944/wiki/Fallback)" = 204
echo "Fallback OK"
