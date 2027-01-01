#!/bin/bash
# Standalone native integration test, run unprivileged with Caddy and Anubis installed.
set -eu
cd "$(dirname "$0")"
stage=$(mktemp -d)
cp pressure*.caddy pressure.py page_policy.py "$stage/"
cp login-browser.yaml dronebl.py login.yaml rate.caddy rate.yaml recent-changes.yaml refresh.py crawlers.py "$stage/"
cp "${1:-counter/target/release/cloudwiki-rate}" "$stage/cloudwiki-rate"
sed "s|/etc/cloudwiki/secrets/recent-key|$stage/recent-key|;s/16381/16382/" ../../../docker/mediawiki/recent-grant.php > "$stage/grant.php"
cd "$stage"
if ss -H -ltn 'sport = :18940' | grep -q .; then exit 1; fi
head -c 32 /dev/urandom > recent-key
for port in 16382 18923 18924 18925 18926 18927 18928 18929 18930 18931 18932 18933 18934 18935 18936; do
    if ss -H -ltn "sport = :$port" | grep -q .; then echo "Busy port $port"; exit 1; fi
done
python3 -B -c 'import refresh as r;r.ROOT=r.Path.cwd();p,c=r.render(["1.10.16.0/20","2001:678:254::/48"],["127.0.0.1/32"]);open("policy.yaml","w").write(p);open("check.caddy","w").write(c)'
export XDG_CONFIG_HOME=$PWD/conf XDG_DATA_HOME=$PWD/data
cat >Caddyfile <<'EOF'
{
 admin off
 auto_https off
 servers {
  trusted_proxies static 127.0.0.1/32
  client_ip_headers CF-Connecting-IP
 }
}
http://:18936 {
 bind 127.0.0.1
 @hit header X-Test-Cache hit
 respond @hit "rendered" 200
 respond 404
}
http://:18925 {
 bind 127.0.0.1
 route {
  reverse_proxy /w/User:Rendered 127.0.0.1:18936 {
   @miss status 404
   handle_response @miss {
    route {
     rewrite * /index.php
     import check.caddy
     respond 204
    }
   }
  }
  @article {
   path /w/*
   not path_regexp scriptEntry ^/w/(index|api|load|rest)[.]php(/.*)?$
  }
  rewrite @article /index.php
  route {
   import check.caddy
   @submission method POST
   respond @submission "{http.request.body}" 200
   respond 204
  }
 }
}
EOF
/usr/local/libexec/cloudwiki-anubis -bind 127.0.0.1:18923 -metrics-bind 127.0.0.1:18924 -target= -cookie-prefix cw-anubis -dynamic-cookie-suffix=false -policy-fname "$PWD/policy.yaml" -slog-level WARN >log 2>&1 &
a=$!
sed -i s/:8923/:18923/ check.caddy
sed -i "s|/var/lib/cloudwiki-drop/|$PWD/|g" check.caddy
sed -i 's/:8925/:18928/g;s/:8923/:18923/g;s/:8926/:18926/g' rate.caddy pressure*.caddy
sed -i 's/:8928/:18929/g;s/:8932/:18931/g;s/:8934/:18933/g;s/:8935/:18934/g;s/:894/:1894/g' rate.caddy pressure*.caddy
python3 -B - <<'PY'
from pathlib import Path
import crawlers
for policy in ('rate.yaml', 'recent-changes.yaml'):
    p = Path(policy)
    p.write_text(crawlers.render({'Googlebot': ['8.8.8.0/24'], 'meta-webindexer': ['192.0.2.64/26']}, p.read_text()))
PY
redis-server --bind 127.0.0.1 --port 16382 --save "" --appendonly no >redislog 2>&1 &
rd=$!
cat >pages.json <<'EOF'
{"languages":{"es":[{"Especial":-1,"Usuaria":2},{"Userlogin":["Entrar"],"Recentchangeslinked":["CambiosEnEnlazadas"]}],"ko":[{"특수":-1,"미디어위키":8},{"Recentchanges":["최근바뀜"]}]},"sites":[["es.test","es",{"Member":2}],["ko.test","ko",{}]]}
EOF
# Exercise the hourly boundary independently of the lower farm-wide threshold.
python3 -B - <<'PY' >pressure.log 2>&1 &
from pathlib import Path
import page_policy
page_policy.PAGES = Path('pages.json')
page_policy.CRAWLERS = Path('recent-changes.yaml')
from pressure import Pressure, application, web
Pressure.level = lambda self, now: 0
web.run_app(application(16382),host='127.0.0.1',port=18940,access_log=None)
PY
tracker=$!
CREDENTIALS_DIRECTORY=$PWD CW_RATE_REDIS_PORT=16382 CW_RATE_PORT=18928 ./cloudwiki-rate >counter.log 2>&1 &
counter=$!
/usr/local/libexec/cloudwiki-anubis -bind 127.0.0.1:18926 -metrics-bind 127.0.0.1:18927 -target= -cookie-prefix cw-rate -cookie-expiration-time 1h -dynamic-cookie-suffix=false -policy-fname "$PWD/rate.yaml" -slog-level WARN >rlog 2>&1 &
ra=$!
/usr/local/libexec/cloudwiki-anubis -bind 127.0.0.1:18929 -metrics-bind 127.0.0.1:18930 -target= -base-prefix /.within.website/cw-recent -cookie-prefix cw-recent -dynamic-cookie-suffix=false -policy-fname "$PWD/recent-changes.yaml" -slog-level WARN >recentlog 2>&1 &
rc=$!
# Only documentation addresses and synthetic listings in the test farm.
python3 -B - <<'PY' >dnslog 2>&1 &
import dronebl
from aiohttp import web
dronebl.query_name = lambda ip, zone: ip
async def synthetic(ip, zone):
    return ip == '192.0.2.36' or ip == ('192.0.2.33' if zone == dronebl.S5H else '192.0.2.35')
dronebl.resolve = synthetic
web.run_app(dronebl.app(dronebl.Checker().lookup), host='127.0.0.1', port=18933)
PY
dns=$!
/usr/local/libexec/cloudwiki-anubis -bind 127.0.0.1:18931 -metrics-bind 127.0.0.1:18932 -target= -base-prefix /.within.website/cw-login -cookie-prefix cw-login -cookie-expiration-time 1h -dynamic-cookie-suffix=false -policy-fname "$PWD/login.yaml" -slog-level WARN >loginlog 2>&1 &
la=$!
/usr/local/libexec/cloudwiki-anubis -bind 127.0.0.1:18934 -metrics-bind 127.0.0.1:18935 -target= -base-prefix /.within.website/cw-browser -cookie-prefix cw-browser -cookie-expiration-time 24h -dynamic-cookie-suffix=false -policy-fname "$PWD/login-browser.yaml" -slog-level WARN >browserlog 2>&1 &
browser=$!
caddy run --config Caddyfile >clog 2>&1 &
b=$!
trap 'kill $a $b $tracker $rd $counter $ra $rc $dns $la $browser 2>/dev/null || true; wait || true; rm -rf -- "$stage"' EXIT
sleep 2
for pid in "$tracker" "$b" "$dns" "$la" "$browser"; do kill -0 "$pid" || { cat pressure.log clog dnslog loginlog browserlog; exit 1; }; done
 python3 - <<'PY'
import hashlib,http.client,json,re,urllib.parse,http.cookies
cookies={}
def get(path,ip="192.0.2.10",host="example.test",method="GET",body=None,extra_headers=None):
 c=http.client.HTTPConnection("127.0.0.1",18925,timeout=5)
 headers={"Host":host,"X-CW-Retry":"99999","X-CW-Over":"yes","CF-Connecting-IP":ip,"User-Agent":"TestBrowser"}
 if cookies:
  headers["Cookie"]="; ".join(f"{k}={v}" for k,v in cookies.items())
 headers.update(extra_headers or {})
 c.request(method,path,body=body,headers=headers)
 r=c.getresponse()
 get.referrer=r.getheader("Referrer-Policy")
 if r.status in (403,307):
  assert r.getheader("Cache-Control")=="private, no-store"
 if r.status in (418,429):
  assert r.getheader("Cache-Control")=="private, no-store"
  retry=r.getheader("Retry-After")
  if r.status==418:
   assert retry is None
  else:
   assert 1 <= int(retry) <= 3600
   assert expected-3 <= int(retry) <= expected
   print("Retry-After",retry)
 else:
  assert r.getheader("Retry-After") is None
 for key,v in r.getheaders():
  if key.lower()=="set-cookie":
   name,val=v.split(";")[0].split("=",1)
   if name in ("cw-recent-auth","cw-login-auth","cw-browser-auth") and val:
    assert re.search(r"(?:^|; )Path=/;",v),v.split(";")[1:]
   if name=='__Host-cw-browser':
    assert all(field in v for field in ('Path=/','Secure','HttpOnly','SameSite=Lax'))
    assert 'Domain=' not in v and get.referrer=='no-referrer'
    assert ('Max-Age=120' if r.status==307 else 'Max-Age=86400') in v
   cookies[name]=val
 if r.status!=204:print(path.split("?")[0],r.status,r.getheader("Location"),r.getheader("Cache-Control"),list(cookies))
 return r.status,r.read(),r.getheader("Location")
def finish_challenge(body,path,prefix="",ip="192.0.2.10"):
 data=json.loads(re.search(b'id="anubis_challenge"[^>]*>([^<]*)',body)[1])["challenge"]
 for i in range(2000000):
  digest=hashlib.sha256((data["randomData"]+str(i)).encode()).hexdigest()
  if digest.startswith("0"*data["difficulty"]):break
 else:
  raise AssertionError("Challenge search exceeded test budget")
 target="https://example.test"+path
 params=dict(redir=target,id=data["id"],nonce=i,response=digest,elapsedTime=500)
 status,_,dest=get(prefix+'/.within.website/x/cmd/anubis/api/pass-challenge?'+urllib.parse.urlencode(params),ip=ip)
 assert status==302 and dest==target
 return data
listed='192.0.2.33'
visitor='192.0.2.81'
rendered='/w/User:Rendered'
assert get(rendered,ip=visitor,extra_headers={'X-Test-Cache':'hit'})[:2]==(200,b'rendered')
assert get(rendered,ip=visitor)[0]==307
for url in ['/', '/w/Main_Page','/w/Example','/w/Book:Example','/wiki/Test?action=view',
            '/w/api.php?diff=1','/rest.php/v1/User:Test','/index.php?title=Main_Page']:
 assert get(url,ip=visitor,extra_headers={'X-CW-Page':'cookie'})[0]==204,url
for url in ['/wiki/Special:UserLoginHelp','/wiki/Special:CreateAccountHelp','/wiki/Special:PasswordReset',
            '/w/MediaWiki:Common.css','/wiki/User%20talk:Test','/index.php?title=User%3ATest',
            '/w/Test?action=history','/w/Test?diff=prev','/wiki/Test?oldid=42','/w/Test?action=edit',
            '/w/Test?veaction=edit','/w/Test?useformat=mobile','/w/Test?mobileaction=toggle_view_mobile','/w/Especial:Buscar',
            '/w/Usuaria:Test','/w/Member:Test']:
 assert get(url,ip=visitor,host='es.test')[0]==307,url
assert get('/w/Especial:Entrar',ip='192.0.2.33',host='es.test')[0]==403
assert get('/w/Especial:CambiosEnEnlazadas/Test',ip=visitor,host='es.test')[0]==418
assert get(urllib.parse.quote('/w/특수:최근바뀜'),ip=visitor,host='ko.test')[0]==418
assert get('/w/Special:Search',ip='8.8.8.8',extra_headers={'User-Agent':'Googlebot/1.0'})[0]==204
cookies.clear()
print('Renderer cache and localized page rules passed')
login='/wiki/Special:UserLogin'
prefix='/.within.website/cw-login'
assert get(login,ip='192.0.2.34',extra_headers={'X-CW-Listed':'yes'})[0]==307
import time,base64
import redis,ipaddress,subprocess
db=redis.Redis(port=16382)
def abandon_key(ip):
 return 'abandon:'+hashlib.sha256(ipaddress.ip_address(ip).packed).hexdigest()
auth='auth.nozomi.wiki'
ordinary='192.0.2.34'
wiki='leetcraft.nozomi.wiki'
path='/w/Special:UserLogin?returnto=Main%20Page&returntoquery=a%3Db%26c%3Dd'
signup=path.replace('UserLogin','CreateAccount')
for value in ('theme=dark', '__Host-cw-browser=invalid', ''):
 cookies.clear()
 headers={'Cookie':value}
 assert get(path,ip=ordinary,host=wiki,extra_headers=headers)[0]==307
 assert get(path,ip=ordinary,host=wiki,method='HEAD',extra_headers=headers)[0]==307
 assert get(path,ip=ordinary,host=wiki,method='POST',body=b'form=test',extra_headers=headers)[:2]==(200,b'form=test')
 assert get(path,ip=listed,host=wiki,extra_headers=headers)[0]==403
cookies.clear()
assert get(path,ip=ordinary,host=wiki,extra_headers={'Authorization':'Test placeholder'})[0]==307
cookies.clear()
for form in ('/wiki/Special%3ACreateAccount','/index.php/Special:CreateAccount',
             '/w/index.php?title=Special%3ACreateAccount','/index.php?title=Special:CreateAccount'):
 cookies.clear()
 assert get(form,ip=ordinary,method='HEAD')[0]==307,form
 assert get(form,ip=listed)[0]==403,form
for ip in (ordinary,listed):
 cookies.clear()
 assert get(signup,ip=ip,host=wiki,method='POST',body=b'form=test')[:2]==(200,b'form=test')
 for shared in (auth,'auth.cloudwiki.us'):
  for form in (signup,'/leetcraftwiki/wiki/Special:CreateAccount','/123/w/index.php?title=Special:CreateAccount'):
   assert get(form,ip=ip,host=shared)[0]==204,form
cookies.clear()
# A probe cannot act as clearance. Verification is local, single-use and IP-bound.
ordinary='192.0.2.79'
spoof={'X-Real-IP':ordinary,'X-Forwarded-For':ordinary,'X-CW-Return':'//other.test/'}
code,_,target=get(signup,ip=ordinary,host=wiki,extra_headers=spoof)
assert code==307 and re.fullmatch(r'/[.]within[.]website/cw-cookie/verify[?]id=[A-Za-z0-9_-]{32}',target)
assert db.zcard(abandon_key(ordinary))==1
probe=cookies['__Host-cw-browser']
assert probe.startswith('probe.')
assert get(target,ip=ordinary,host=wiki,extra_headers={'Cookie':''})[0]==403
assert get(target,ip='192.0.2.37',host=wiki,extra_headers=spoof)[0]==403
assert get(target,ip=ordinary,host='other.test')[0]==403
assert get(path,ip=ordinary,host=wiki)[0]==307
code,_,dest=get(target,ip=ordinary,host=wiki)
assert code==302 and dest==signup,(code,dest)
assert not db.exists(abandon_key(ordinary))
clearance=cookies['__Host-cw-browser']
assert clearance.startswith('clear.')
assert get(target,ip=ordinary,host=wiki)[0]==403
assert get(signup,ip=ordinary,host=wiki)[0]==204
assert get(path,ip=ordinary,host=wiki)[0]==204
assert get(path,ip=ordinary,host=wiki,method='POST',body=b'form=test')[:2]==(200,b'form=test')
for ip,site in [('192.0.2.37',wiki),(ordinary,'other.test')]:
 cookies['__Host-cw-browser']=clearance
 assert get(path,ip=ip,host=site,extra_headers=spoof)[0]==307
cookies['__Host-cw-browser']=clearance+'x'
assert get(path,ip=ordinary,host=wiki)[0]==307
cookies['__Host-cw-browser']=clearance
assert get(path,ip='::ffff:'+ordinary,host=wiki)[0]==204
cookies.clear()
code,_,verify=get(path,ip='2001:db8::1',host=wiki,method='HEAD')
assert code==307
assert get(verify,ip='2001:db8::2',host=wiki,method='HEAD')[0]==403
assert get(verify,ip='2001:db8::1',host=wiki,method='HEAD')[::2]==(302,path)
assert get(path,ip='2001:db8::1',host=wiki)[0]==204
assert get(path,ip='2001:db8::2',host=wiki)[0]==307
print('307 cookie challenge, IP and host binding OK')
assert b'anubis_challenge' in get(path,ip=listed,host=wiki)[1]
cookies.clear()
assert get(path,ip=ordinary,host=wiki,method='POST',body=b'form=test')[0]==418
cookies.clear()
assert get('/w/index.php?title=Special%3AUserLogin',ip=ordinary,host=wiki)[0]==307
cookies.clear()
for shared in (auth, 'auth.cloudwiki.us'):
 for form in ('/leetcraftwiki/wiki/Special:UserLogin','/123/w/index.php?title=Special%3AUserLogin'):
  assert get(form,ip=ordinary,host=shared)[0]==204
  assert get(form,ip=ordinary,host=shared,method='POST',body=b'form=test')[:2]==(200,b'form=test')
assert get('/metawiki/wiki/Special:CentralAutoLogin/checkLoggedIn',ip=ordinary,host=auth)[0]==204
cookies.clear()
for path in ['/w/Special:Login','/wiki/Special%3AUserlogin','/index.php?title=Special%3AUserLogin',
             '/w/index.php?title=Special:Userlogin','/index.php/Special:UserLogin',
             '/123/wiki/Special:UserLogin','/metawiki/w/index.php?title=Special%3AUserLogin']:
 cookies.clear()
 assert get(path,ip=listed,host='auth.nozomi.wiki')[0]==403,path
for path in ['/w/api.php?action=login','/api.php?title=Special:UserLogin','/wiki/Special:CentralLogin/start']:
 assert get(path,ip=listed)[0]==204,path
cookies.clear()
payload=b'form=test'
assert get(login,ip=listed,method='POST',body=payload)[0]==403
code,body,_=get(login,ip=listed)
assert code==403
assert get(prefix+'/.within.website/x/cmd/anubis/static/js/main.mjs',ip=listed)[0]==200
assert db.zcard(abandon_key(listed))==1
assert finish_challenge(body,login,prefix,ip=listed)['difficulty']==2
assert not db.exists(abandon_key(listed))
assert cookies.get('cw-login-auth')
assert get(signup,ip=listed)[0]==204
assert get(login,ip=listed)[0]==204
assert get(login,ip=listed,method='POST',body=payload)[:2]==(200,payload)
assert get(login,ip='192.0.2.35')[0]==403
cookies.clear()
both='192.0.2.36'
code,body,_=get(login,ip=both)
assert code==403
assert finish_challenge(body,login,prefix,ip=both)['difficulty']==2
assert get(login,ip=both)[0]==204
cookies.clear()
k="hour:"+hashlib.sha256(ipaddress.ip_address("192.0.2.10").packed).hexdigest()
linked='/w/Special:RecentChangesLinked?target=Example&days=14&hidebots=1'
linked_urls=[linked, '/wiki/Special%3ARecentChangesLinked', '/w/Special:RecentChangesLinked/Example',
             '/index.php?title=Special%3ARecentChangesLinked&target=Example',
             '/w/index.php?title=Special:RecentChangesLinked%2FExample', '/index.php/Special:RecentChangesLinked']
for url in ['/w/Special:RecentChanges?days=14', '/wiki/Special%3ARecentChanges', '/index.php?title=Special%3ARecentChanges', *linked_urls]:
 cookies.clear()
 code,body,_=get(url,ip="192.0.2.20")
 assert code==418
 assert json.loads(re.search(b'id="anubis_challenge"[^>]*>([^<]*)',body)[1])["challenge"]["difficulty"]==2
 if url.startswith('/w/'):
  prefix="/.within.website/cw-recent"
  assert get(prefix+'/.within.website/x/cmd/anubis/static/js/main.mjs',ip="192.0.2.20")[0]==200
  finish_challenge(body,url,prefix,ip="192.0.2.20")
  assert cookies.get("cw-recent-auth")
  assert get(url,ip="192.0.2.20")[0]==204
  assert get(linked,ip="192.0.2.20")[0]==204
  assert get('/w/Special:RecentChanges',ip="192.0.2.20")[0]==204
 cookies.clear()
 for header in ({"Cookie":"session=test"}, {"Authorization":"Bearer test"},
                {"Cookie":"__Host-cw-verified=invalid","X-CW-Verified":"yes"},
                {"Cookie":"cw-recent-auth=invalid"}):
  cookies.clear()
  assert get(url,ip="192.0.2.20",extra_headers=header)[0]==418
cookies.clear()
# Exercise the actual PHP issuer and logout hook against the isolated store.
def grant(logout=False):
 php = """
 require 'grant.php';
 $_SERVER['HTTP_HOST']='example.test';
 class RequestStub {
  function getSession(){return $this;}
  function getUser(){return $this;}
  function isPersistent(){return true;}
  function getId(){return 'test-session';}
  function isNamed(){return true;}
  function equals($other){return $this === $other;}
  function response(){return $this;}
  function setCookie($name,$value,$expires,$options){echo "$name=$value";}
 }
 $request=new RequestStub();
 FarmRecentGrant::update($request,$request,$argv[1] === 'logout');
 """
 return subprocess.check_output(['php','-r',php,'logout' if logout else 'issue'],text=True)
token=grant()
assert token.startswith('__Host-cw-verified=')
url='/w/Special:RecentChanges'
def check_grant(value,host="example.test"):
 cookies.clear()
 return get(url,ip="192.0.2.20",host=host,extra_headers={"Cookie":value})[0]
assert check_grant(token)==204
assert get('/w/Test?action=edit',ip='192.0.2.20',extra_headers={'Cookie':token})[0]==204
assert get('/w/Special:UserLogin',ip='192.0.2.20',extra_headers={'Cookie':token})[0]==204
assert get(linked,ip="192.0.2.20",extra_headers={"Cookie":token})[0]==204
# Advance isolated Redis scores instead of sleeping for three grace windows.
visitor='192.0.2.77'
key=abandon_key(visitor)
for site in ('one.test','two.test'):
 cookies.clear()
 assert get(linked,ip=visitor,host=site)[0]==418
assert db.zcard(key)==1 and 3500<db.ttl(key)<=3600
now=db.time()[0]
db.delete(key)
db.zadd(key,{b'first':now-1200,b'second':now-700,b'pending':now-60})
cookies.clear()
assert get('/wiki/Test',ip=visitor,extra_headers={'X-CW-Abandoned':'yes'})[0]==204
db.zadd(key,{b'pending':now-301})
assert get('/w/Special:UserLogin',ip=visitor)[0]==418
cookies.clear()
for exempt in ('/api.php','/w/api.php','/rest.php/v1','/load.php','/images/a/b','/skins/a.js',
               '/wiki/Special:CentralLogin/start','/index.php?title=Special:DiscordCallback'):
 assert get(exempt,ip=visitor)[0]==204,exempt
assert get('/wiki/Test',ip=visitor,method='POST',body=b'edit')[:2]==(200,b'edit')
assert get('/wiki/Test',ip=visitor,extra_headers={'Cookie':token})[0]==204
assert get('/wiki/Test',ip='192.0.2.78')[0]==204
assert get('/wiki/Test',ip=visitor,extra_headers={'X-CW-Event':'solved'})[0]==418
cookies.clear()
db.zadd(abandon_key('8.8.8.8'),{b'a':now-1200,b'b':now-700,b'c':now-400})
assert get('/wiki/Test',ip='8.8.8.8',extra_headers={'User-Agent':'Googlebot/1.0'})[0]==204
db.delete(abandon_key('8.8.8.8'))
assert get('/w/Example',ip=visitor,method='HEAD')[0]==418
cookies.clear()
url2='/wiki/Test?days=7'
code,body,_=get(url2,ip=visitor,extra_headers={'X-CW-Verified':'yes','Cookie':'session=x'})
assert code==418,code
assert finish_challenge(body,url2,'/.within.website/cw-recent',ip=visitor)['difficulty']==2
assert not db.exists(key)
cookies.clear()
assert get('/wiki/Test',ip=visitor,host='other.test')[0]==204
db.zadd(key,{b'old':now-3601,b'b':now-800,b'c':now-400})
assert get('/wiki/Test',ip=visitor)[0]==204 and db.zcard(key)==2
print('Abandonment grace, exemptions, challenge, reset and expiry OK')
import hmac,time
grant_id=token.split('.')[1]
payload=f"{int(time.time())-1}.{grant_id}"
with open("recent-key","rb") as key:
 signature=hmac.digest(key.read(),f"recent-v1\nexample.test\n{payload}".encode(),"sha256").hex()
assert check_grant(f"__Host-cw-verified={payload}.{signature}")==418
assert check_grant(token,'other.test')==418
assert check_grant(token[:-1]+('1' if token[-1]=='0' else '0'))==418
grant(logout=True)
assert check_grant(token)==418
assert grant()==''
cookies.clear()
assert get(linked,ip="192.0.2.20",method='HEAD')[0]==418
cookies.clear()
assert get(linked,ip="192.0.2.20",method='POST',body=b'form=test')[:2]==(200,b'form=test')
assert get('/w/Special:RecentChangesLinkedHelp',ip="192.0.2.20")[0]==307
assert get('/api.php?title=Special:RecentChangesLinked',ip="192.0.2.20")[0]==204
meta={"User-Agent":"Mozilla/5.0 (compatible; meta-webindexer/1.1 (+https://example.org))"}
for path in ['/w/Special:RecentChanges','/wiki/Special:RecentChanges?from=20261231&days=7',linked]:
 cookies.clear()
 assert get(path,ip='192.0.2.65',extra_headers=meta)[0]==418
cookies.clear()
bot={"User-Agent":"Googlebot/1.0"}
for path in ['/w/Special:RecentChanges', '/wiki/Special%3ARecentChanges', '/index.php?title=Special%3ARecentChanges', *linked_urls]:
 for method in ('GET','HEAD'):
  assert get(path,ip='8.8.8.8',extra_headers=bot,method=method)[0]==204
assert get('/w/Special:RecentChanges',ip='192.0.2.20',extra_headers=bot)[0]==418
cookies.clear()
assert get('/w/Special:RecentChanges',ip='8.8.8.8')[0]==418
cookies.clear()
assert get('/w/Special:UserLogin',ip='8.8.8.8',extra_headers=bot)[0]==307
cookies.clear()
assert get('/w/Special:RecentChanges',ip='1.10.16.0',extra_headers=bot)[0]==401
cookies.clear()
for url in ['/api.php','/rest.php/a','/load.php','/images/example.jpg','/skins/a.js']:
 assert get(url)[0]==204
assert not db.exists(k)
assert get('/wiki/Page','1.10.16.0','foo.nozomi.wiki')[0]==204
assert get('/wiki/Page','1.10.16.0')[0]==401
cookies.clear()
assert get('/wiki/A',host='foo.nozomi.wiki')[0]==204
assert db.zcard(k)==1,db.zcard(k)
assert get('/wiki/Test','::ffff:192.0.2.10')[0]==204
assert db.zcard(k)==2
for n in range(998):assert get('/index.php',host='bar.nozomi.wiki')[0]==204,n
print("first 1000 pass",db.zcard(k))
# Stagger the two oldest requests. The next attempt needs both to expire.
s,us=db.time()
now=s*1000000+us
expected=120
first,second=db.zrange(k,0,1)
db.zadd(k,{first:now-3580000000, second:now-3480000000})
code,body,_=get('/wiki/Test?a=1&b=2')
assert code==429
assert get('/.within.website/x/cmd/anubis/static/js/main.mjs')[0]==200
data=finish_challenge(body,'/wiki/Test?a=1&b=2')
assert not db.exists(abandon_key('192.0.2.10'))
assert get('/wiki/Test?a=1&b=2')[0]==204
import base64
claims=json.loads(base64.urlsafe_b64decode(cookies["cw-rate-auth"].split(".")[1]+"==="))
assert data["difficulty"] == 4
assert 3590<claims['exp']-db.time()[0]<=3600
assert db.zcard(k)==1001
assert get('/wiki/Test','2001:db8::1')[0]==204
db.zadd(k,{m:1 for m in db.zrange(k,0,1)})
cookies.clear()
assert get('/wiki/Test')[0]==204
assert db.zcard(k)==1000
print('window expiry ok')
expected=3600-int((db.time()[0]*1000000-db.zrange(k,0,0,withscores=True)[0][1])/1000000)
payload=b'wpTextbox1=preserve+this+edit'
assert get('/index.php?action=submit',method='POST',body=payload)[:2]==(200,payload)
assert db.zcard(k)==1001
assert get('/wiki/Test',method='HEAD')[:2]==(429,b'')
assert get('/wiki/Test')[0]==429
print('over-limit POST counted and preserved; HEAD and GET challenged')
PY
kill "$dns"; wait "$dns" || true
test "$(curl -sS -o /dev/null -w '%{http_code}' -H 'CF-Connecting-IP: 192.0.2.33' http://127.0.0.1:18925/wiki/Special:UserLogin)" = 307
kill "$counter"; wait "$counter" || true
test "$(curl -sS -o /dev/null -w '%{http_code}' -H 'CF-Connecting-IP: 192.0.2.2' http://127.0.0.1:18925/wiki/Failover)" = 204
echo 'Fallback OK'
