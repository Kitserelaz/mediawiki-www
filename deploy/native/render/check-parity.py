#!/usr/bin/env python3
"""Automated live parity checker for cloudwiki-render (Rust Mustache vs native PHP).

Usage on production:
    sudo -n python3 /var/www/deploy/native/render/check-parity.py
    sudo -n python3 /var/www/deploy/native/render/check-parity.py --host meta.nozomi.wiki --uri /w/Main_Page
"""

import argparse
import difflib
import hashlib
import hmac
from html.parser import HTMLParser
import json
import os
import re
import socket
import struct
import subprocess
import sys
import tempfile
import time


def redis_cmd(host: str, port: int, *args: str) -> bytes:
    with socket.create_connection((host, port), timeout=1.0) as s:
        buf = f"*{len(args)}\r\n".encode()
        for a in args:
            ab = a.encode("utf-8")
            buf += f"${len(ab)}\r\n".encode() + ab + b"\r\n"
        s.sendall(buf)
        return s.recv(1024)


def unix_cmd(sock_path: str, payload: bytes) -> bytes:
    with socket.socket(socket.AF_UNIX) as s:
        s.settimeout(2.0)
        s.connect(sock_path)
        s.sendall(payload)
        out = b""
        while True:
            chunk = s.recv(4096)
            if not chunk:
                break
            out += chunk
        return out


def fetch(host: str, uri: str, resolve_ip: str, headers: tuple[str, ...] = ()) -> tuple[dict[str, str], int, float, str]:
    with tempfile.NamedTemporaryFile(delete=False) as tf:
        body_path = tf.name
    try:
        cmd = [
            "curl",
            "-sS",
            "-D",
            "-",
            "-o",
            body_path,
            "-w",
            "\n__CURL__ %{http_code} %{time_starttransfer}",
            "-H",
            f"Host: {host}",
            "--resolve",
            f"{host}:443:{resolve_ip}",
        ]
        for h in headers:
            cmd += ["-H", h]
        cmd.append(f"https://{host}{uri}")
        raw = subprocess.check_output(cmd, timeout=20).decode("utf-8", errors="replace")
        body = open(body_path, "r", encoding="utf-8", errors="replace").read()
    finally:
        if os.path.exists(body_path):
            os.remove(body_path)

    status = 0
    ttfb = 0.0
    hdrs: dict[str, str] = {}
    set_cookies: list[str] = []
    for line in raw.splitlines():
        if line.startswith("__CURL__ "):
            parts = line.split()
            status = int(parts[1])
            ttfb = float(parts[2])
        elif ":" in line and not line.startswith("HTTP/"):
            k, v = line.split(":", 1)
            kl = k.strip().lower()
            vv = v.strip()
            if kl == "set-cookie":
                set_cookies.append(vv)
            hdrs[kl] = vv
    if set_cookies:
        hdrs["__set_cookies__"] = "\n".join(set_cookies)
    return hdrs, status, ttfb, body


def collapse_ws(html: str) -> str:
    return re.sub(r"\s+", " ", html).strip()


def extract_rl_modules(html: str) -> set[str]:
    m = re.search(r"RLPAGEMODULES=\[(.*?)\]", html)
    if not m:
        return set()
    return set(re.findall(r'"([^"]+)"', m.group(1)))


def dup_class_attrs(html: str) -> list[str]:
    return re.findall(r'<a[^>]*class="[^"]*"[^>]*class="', html)


class InvariantScanner(HTMLParser):
    """Generic HTML invariant checker: duplicate attrs on any tag and raw Mustache tags."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=False)
        self.dup_attrs: list[str] = []
        self.raw_mustache: list[str] = []
        self._skip_depth = 0

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        seen: set[str] = set()
        for k, _ in attrs:
            kl = k.lower()
            if kl in seen:
                self.dup_attrs.append(f"<{tag} {kl}=...>")
            seen.add(kl)
        if tag.lower() in ("script", "style", "code", "pre"):
            self._skip_depth += 1

    def handle_endtag(self, tag: str) -> None:
        if tag.lower() in ("script", "style", "code", "pre") and self._skip_depth > 0:
            self._skip_depth -= 1

    def handle_data(self, data: str) -> None:
        if self._skip_depth == 0 and ("{{" in data or "}}" in data):
            snippet = data.strip()[:60]
            if snippet:
                self.raw_mustache.append(snippet)


class DomSignatureParser(HTMLParser):
    """Flattens HTML into comparable structural nodes (ignoring script/style bodies)."""

    VOID_TAGS = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "param", "source", "track", "wbr"}

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.nodes: list[str] = []
        self._in_raw = 0

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        t = tag.lower()
        norm_attrs: list[str] = []
        for k, v in attrs:
            kl = k.lower()
            if v is None:
                norm_attrs.append(kl)
                continue
            vv = re.sub(r"\s+", " ", v).strip()
            if kl == "class":
                vv = " ".join(sorted(set(vv.split())))
            norm_attrs.append(f'{kl}="{vv}"')
        norm_attrs.sort()
        self.nodes.append(f"<{t} {' '.join(norm_attrs)}>".replace(" >", ">"))
        if t in ("script", "style"):
            self._in_raw += 1

    def handle_endtag(self, tag: str) -> None:
        t = tag.lower()
        if t in ("script", "style") and self._in_raw > 0:
            self._in_raw -= 1
        if t not in self.VOID_TAGS:
            self.nodes.append(f"</{t}>")

    def handle_data(self, data: str) -> None:
        if self._in_raw > 0:
            return
        txt = re.sub(r"\s+", " ", data).strip()
        if txt:
            self.nodes.append(f"TEXT:{txt}")


def scan_invariants(html: str) -> tuple[list[str], list[str]]:
    sc = InvariantScanner()
    sc.feed(html)
    return sc.dup_attrs, sc.raw_mustache


def dom_signature(html: str) -> list[str]:
    p = DomSignatureParser()
    p.feed(html)
    return p.nodes


def extract_json_object(html: str, prefix: str) -> dict | None:
    idx = html.find(prefix)
    if idx < 0:
        return None
    start = idx + len(prefix)
    if start >= len(html) or html[start] != "{":
        return None
    try:
        obj, _ = json.JSONDecoder().raw_decode(html, start)
        return obj if isinstance(obj, dict) else None
    except json.JSONDecodeError:
        return None


def diff_json_dict(rust_obj: dict | None, php_obj: dict | None, ignore_keys: set[str] = frozenset()) -> list[str]:
    if rust_obj is None or php_obj is None:
        return [f"missing JSON object (rust={rust_obj is not None}, php={php_obj is not None})"]
    diffs: list[str] = []
    for k in sorted(set(rust_obj) | set(php_obj)):
        if k in ignore_keys:
            continue
        if k not in rust_obj:
            diffs.append(f"-{k}: {json.dumps(php_obj[k])[:80]}")
        elif k not in php_obj:
            diffs.append(f"+{k}: {json.dumps(rust_obj[k])[:80]}")
        elif rust_obj[k] != php_obj[k]:
            diffs.append(f"~{k}: rust={json.dumps(rust_obj[k])[:40]} php={json.dumps(php_obj[k])[:40]}")
    return diffs


def make_grant_cookie(key: bytes, host: str, tid: str, ttl: int = 60) -> str:
    exp = int(time.time()) + ttl
    payload = f"{exp}.{tid}"
    sig = hmac.new(key, f"recent-v1\n{host}\n{payload}".encode(), hashlib.sha256).hexdigest()
    return f"__Host-cw-verified={payload}.{sig}"


def load_prod_env(path: str = "/etc/cloudwiki/production.env") -> dict[str, str]:
    """Load key=value pairs from native production.env without shell evaluation."""
    env = os.environ.copy()
    if os.path.exists(path):
        with open(path, "r", encoding="utf-8") as fh:
            for raw in fh:
                line = raw.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                k, v = line.split("=", 1)
                k = k.strip()
                v = v.strip()
                if len(v) >= 2 and v[0] == v[-1] and v[0] in ("'", '"'):
                    v = v[1:-1]
                env[k] = v
    env.setdefault("MW_SECRETS_FILE", "/etc/cloudwiki/secrets/farm.json")
    return env


def mint_ephemeral_session(wiki: str, username: str) -> tuple[str, str]:
    """Mint a temporary MediaWiki session via CLI; returns (cookie_header, session_id)."""
    php_code = (
        "$u = \\MediaWiki\\MediaWikiServices::getInstance()->getUserFactory()->newFromName("
        + json.dumps(username)
        + "); "
        "if (!$u || !$u->isNamed()) { fwrite(STDERR, 'Invalid user'); exit(1); } "
        "$sm = \\MediaWiki\\Session\\SessionManager::singleton(); "
        "$req = new \\MediaWiki\\Request\\FauxRequest([], true); "
        "$sess = $sm->getEmptySession($req); "
        "$sess->setUser($u); "
        "$sess->setRememberUser(false); "
        "$sess->persist(); "
        "$sess->save(); "
        "$resp = $req->response(); "
        "$ref = new ReflectionClass($resp); "
        "$p = $ref->getProperty('cookies'); "
        "$p->setAccessible(true); "
        "$pairs = []; "
        "foreach ($p->getValue($resp) as $k => $v) { "
        "$val = is_array($v) ? (string)($v['value'] ?? '') : (string)$v; "
        "if ($val !== '') { $pairs[] = $k . '=' . $val; } "
        "} "
        "echo json_encode(['id' => $sess->getId(), 'cookie' => implode('; ', $pairs)]) . \"\\n\";\n"
    )
    env = load_prod_env()
    out = subprocess.check_output(
        ["php8.5", "/var/www/mediawiki/maintenance/run.php", "eval", f"--wiki={wiki}"],
        input=php_code.encode("utf-8"),
        env=env,
        timeout=30,
    ).decode("utf-8", errors="replace").strip()
    data = json.loads([line for line in out.splitlines() if line.strip()][-1])
    return str(data["cookie"]), str(data["id"])


def destroy_ephemeral_session(wiki: str, session_id: str) -> None:
    """Immediately invalidate the temporary session."""
    php_code = (
        "$sm = \\MediaWiki\\Session\\SessionManager::singleton(); "
        "$s = $sm->getSessionById(" + json.dumps(session_id) + "); "
        "if ($s) { $s->clear(); $s->unpersist(); }\n"
    )
    env = load_prod_env()
    try:
        subprocess.run(
            ["php8.5", "/var/www/mediawiki/maintenance/run.php", "eval", f"--wiki={wiki}"],
            input=php_code.encode("utf-8"),
            env=env,
            timeout=20,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
    except Exception:
        pass


def main() -> int:
    ap = argparse.ArgumentParser(description="Verify cloudwiki-render parity against native PHP.")
    ap.add_argument("--host", default="meta.nozomi.wiki")
    ap.add_argument("--uri", default="/w/Terms_of_Use")
    ap.add_argument("--wiki", default="metawiki")
    ap.add_argument("--resolve", default="127.0.0.1")
    ap.add_argument("--redis-host", default="127.0.0.1")
    ap.add_argument("--redis-port", type=int, default=16381)
    ap.add_argument("--key-file", default="/etc/cloudwiki/secrets/recent-key")
    ap.add_argument("--render-sock", default="/run/cloudwiki-render/assemble.sock")
    ap.add_argument("--purge-first", action="store_true")
    ap.add_argument("--quick", action="store_true", help="Skip deep DOM and full RLCONF/RLSTATE diff")
    ap.add_argument(
        "--admin-user",
        default="Admin",
        help="Account to mint a temporary ephemeral session for real PHP-vs-Rust deep diff (empty to skip)",
    )
    ap.add_argument(
        "--admin-cookie-file",
        default="/etc/cloudwiki/secrets/parity-admin-cookie",
        help="Optional root-only 0600 file containing real Admin session Cookie header value",
    )
    args = ap.parse_args()

    results: list[tuple[str, bool, str]] = []

    def check(name: str, ok: bool, detail: str = "") -> None:
        results.append((name, ok, detail))
        tag = "PASS" if ok else "FAIL"
        suffix = f" ({detail})" if detail else ""
        print(f"[{tag}] {name}{suffix}")

    if args.purge_first:
        hb = args.host.encode()
        ub = args.uri.encode()
        unix_cmd(args.render_sock, b"PRGU" + struct.pack(">H", len(hb)) + hb + struct.pack(">H", len(ub)) + ub)

    # 1. Warm anonymous request if needed, then fetch Rust anon + PHP anon.
    h_ar, st_ar, t_ar, b_ar = fetch(args.host, args.uri, args.resolve)
    if h_ar.get("x-cw-render") != "mustache-anon":
        h_ar, st_ar, t_ar, b_ar = fetch(args.host, args.uri, args.resolve)
    h_ap, st_ap, t_ap, b_ap = fetch(args.host, args.uri, args.resolve, ("Cookie: cw_force_php=1",))

    check("anon.status_200", st_ar == 200 and st_ap == 200, f"rust={st_ar} php={st_ap}")
    check("anon.rust_header", h_ar.get("x-cw-render") == "mustache-anon", f"got={h_ar.get('x-cw-render')}")
    check("anon.cache_control", "s-maxage=900" in h_ar.get("cache-control", ""), h_ar.get("cache-control", ""))
    check("anon.no_leftover_markers", "<!--cw-" not in b_ar)
    check("anon.no_dup_class_attrs", len(dup_class_attrs(b_ar)) == 0)

    c_ar = len(collapse_ws(b_ar))
    c_ap = len(collapse_ws(b_ap))
    ws_diff = abs(c_ar - c_ap)
    check("anon.collapsed_len_parity", ws_diff <= 16, f"rust={c_ar} php={c_ap} diff={c_ar - c_ap}")
    check(
        "anon.rlpagemodules_parity",
        extract_rl_modules(b_ar) == extract_rl_modules(b_ap),
        f"only_rust={sorted(extract_rl_modules(b_ar) - extract_rl_modules(b_ap))} only_php={sorted(extract_rl_modules(b_ap) - extract_rl_modules(b_ar))}",
    )

    if not args.quick:
        dup_ar, raw_m_ar = scan_invariants(b_ar)
        check("deep.anon.no_dup_attrs_any_tag", len(dup_ar) == 0, ", ".join(dup_ar[:5]))
        check("deep.anon.no_raw_mustache", len(raw_m_ar) == 0, ", ".join(raw_m_ar[:3]))

        rlconf_diffs = diff_json_dict(
            extract_json_object(b_ar, "RLCONF="),
            extract_json_object(b_ap, "RLCONF="),
            ignore_keys={"wgRequestId"},
        )
        check("deep.anon.full_rlconf_parity", len(rlconf_diffs) == 0, "; ".join(rlconf_diffs[:5]))

        rlstate_diffs = diff_json_dict(
            extract_json_object(b_ar, "RLSTATE="),
            extract_json_object(b_ap, "RLSTATE="),
        )
        check("deep.anon.full_rlstate_parity", len(rlstate_diffs) == 0, "; ".join(rlstate_diffs[:5]))

        dom_r = dom_signature(b_ar)
        dom_p = dom_signature(b_ap)
        if dom_r != dom_p:
            diff_lines = [
                l for l in difflib.unified_diff(dom_p, dom_r, fromfile="php", tofile="rust", lineterm="", n=0)
                if l.startswith(("+", "-")) and not l.startswith(("+++", "---"))
            ]
            check("deep.anon.dom_structural_parity", False, f"{len(diff_lines)} diffs; first: " + " | ".join(diff_lines[:4]))
        else:
            check("deep.anon.dom_structural_parity", True, f"{len(dom_r)} identical DOM tokens")

    # 2. Signed-in tests using a temporary Redis grant.
    key = open(args.key_file, "rb").read()
    tid = hashlib.sha256(f"check-parity-{time.time_ns()}".encode()).hexdigest()
    cookie = make_grant_cookie(key, args.host, tid)
    recent_key = f"recent:{tid}"
    profile_key = f"cwrender:user:{tid}"

    sysop_protected = bool(re.search(r'"wgRestrictionEdit":\[[^\]]*"sysop"', b_ap))

    try:
        admin_profile = json.dumps(
            {
                "id": 999999,
                "u": "ParityCheckAdmin",
                "realname": "Parity Admin",
                "edit_count": 420,
                "registration": "20260101000000",
                "new_talk": True,
                "custom_assets": False,
                "cookie_dismissed": True,
                "groups": ["*", "user", "autoconfirmed", "sysop"],
                "group_badges": [{"group": "sysop", "label": "Administrator", "href": ""}],
                "stats": [{"label": "Edits", "value": "420"}],
                "rights": [
                    "edit",
                    "editsemiprotected",
                    "editprotected",
                    "move",
                    "protect",
                    "delete",
                    "purge",
                    "adminlinks",
                ],
                "unread": 5,
                "watched": [args.uri],
                "skin": "citizen",
                "lang": "en",
                "blocked": False,
            },
            separators=(",", ":"),
        )
        redis_cmd(args.redis_host, args.redis_port, "SETEX", recent_key, "60", "active")
        redis_cmd(args.redis_host, args.redis_port, "SETEX", profile_key, "60", admin_profile)

        h_ur, st_ur, t_ur, b_ur = fetch(args.host, args.uri, args.resolve, (f"Cookie: {cookie}",))
        check("admin.status_200", st_ur == 200, f"status={st_ur} ttfb={t_ur*1000:.1f}ms")
        check("admin.rust_header", h_ur.get("x-cw-render") == "mustache-user", f"got={h_ur.get('x-cw-render')}")
        check("admin.private_no_store", "private, no-store" in h_ur.get("cache-control", ""), h_ur.get("cache-control", ""))
        check("admin.no_leftover_markers", "<!--cw-" not in b_ur)
        check("admin.no_dup_class_attrs", len(dup_class_attrs(b_ur)) == 0)
        check("admin.rlconf_identity", '"wgUserName":"ParityCheckAdmin","wgUserId":999999' in b_ur)
        check("admin.rlconf_stats", '"wgUserEditCount":420' in b_ur and '"wgUserRegistration":"20260101000000"' in b_ur)
        check("admin.rlconf_editable", '"wgIsProbablyEditable":true' in b_ur and '"wgRelevantPageIsProbablyEditable":true' in b_ur)
        mods_ur = extract_rl_modules(b_ur)
        check("admin.rl_watch_ajax", "mediawiki.page.watch.ajax" in mods_ur)
        check("admin.rl_notifications", "skins.citizen.notifications" in mods_ur)
        check("admin.echo_badge_5", 'data-counter-text="5"' in b_ur and b_ur.count("citizen-notifications__placeholder-item") == 5)
        check("admin.new_talk_banner", 'class="usermessage"' in b_ur)
        check("admin.cookiewarning_stripped", "mw-cookiewarning-container" not in b_ur)
        check("admin.no_not_logged_in", "Not logged in" not in b_ur)
        check("admin.pt_adminlinks", 'id="pt-adminlinks"' in b_ur)
        check("admin.pt_logout", 'id="pt-logout"' in b_ur)
        check("admin.no_inherited_mw_editsection", 'cdx-button--icon-only mw-editsection"' not in b_ur)
        if not args.quick:
            dup_ur, raw_m_ur = scan_invariants(b_ur)
            check("deep.admin.no_dup_attrs_any_tag", len(dup_ur) == 0, ", ".join(dup_ur[:5]))
            check("deep.admin.no_raw_mustache", len(raw_m_ur) == 0, ", ".join(raw_m_ur[:3]))
            check("deep.admin.no_s_maxage_leak", "s-maxage" not in h_ur.get("cache-control", ""))

        if 'id="ca-viewsource"' in b_ap:
            check(
                "admin.merged_edit_replaces_viewsource",
                'id="ca-ve-edit"' in b_ur and 'id="ca-edit"' in b_ur and 'id="ca-viewsource"' not in b_ur,
            )

        pp_prot = b_ur.find('id="ca-protect"')
        pp_unprot = b_ur.find('id="ca-unprotect"')
        pd, pm, pp, pw = (
            b_ur.find('id="ca-delete"'),
            b_ur.find('id="ca-move"'),
            pp_unprot if pp_unprot > 0 else pp_prot,
            b_ur.find('id="ca-unwatch"'),
        )
        check("admin.cactions_order", 0 < pd < pm < pp < pw, f"pos=({pd},{pm},{pp},{pw})")
        check("admin.cactions_accesskeys", all(f'accesskey="{k}"' in b_ur for k in ("d", "m", "=", "w")))

        # 3. Basic user on sysop-protected page keeps View source.
        if sysop_protected:
            basic = json.dumps(
                {
                    "id": 999998,
                    "u": "BasicParityUser",
                    "groups": ["*", "user"],
                    "rights": ["edit"],
                    "unread": 0,
                    "watched": [],
                    "skin": "citizen",
                    "lang": "en",
                    "blocked": False,
                },
                separators=(",", ":"),
            )
            redis_cmd(args.redis_host, args.redis_port, "SETEX", profile_key, "60", basic)
            h_br, st_br, _, b_br = fetch(args.host, args.uri, args.resolve, (f"Cookie: {cookie}",))
            check(
                "basic.protected_keeps_viewsource",
                st_br == 200 and h_br.get("x-cw-render") == "mustache-user" and 'id="ca-viewsource"' in b_br and 'id="ca-edit"' not in b_br,
            )

        # 4. custom_assets=True falls back to PHP.
        custom = json.dumps(
            {
                "id": 999997,
                "u": "CustomAssetsUser",
                "custom_assets": True,
                "groups": ["*", "user"],
                "rights": ["edit"],
                "skin": "citizen",
                "lang": "en",
                "blocked": False,
            },
            separators=(",", ":"),
        )
        redis_cmd(args.redis_host, args.redis_port, "SETEX", profile_key, "60", custom)
        h_cr, st_cr, _, _ = fetch(args.host, args.uri, args.resolve, (f"Cookie: {cookie}",))
        check("custom_assets.fallback_to_php", st_cr == 200 and "x-cw-render" not in h_cr)
    finally:
        redis_cmd(args.redis_host, args.redis_port, "DEL", recent_key, profile_key)

    # 5. Revoked / deleted grant falls back to PHP.
    h_rr, st_rr, _, _ = fetch(args.host, args.uri, args.resolve, (f"Cookie: {cookie}",))
    check("revoked.fallback_to_php", st_rr == 200 and "x-cw-render" not in h_rr)

    # 6. Real signed-in Admin PHP vs Rust deep DOM diff (cookie file or ephemeral session).
    real_cookie = ""
    ephemeral_session_id = ""
    if args.admin_cookie_file and os.path.isfile(args.admin_cookie_file):
        real_cookie = open(args.admin_cookie_file, "r", encoding="utf-8").read().strip()
    elif args.admin_user:
        try:
            real_cookie, ephemeral_session_id = mint_ephemeral_session(args.wiki, args.admin_user)
            check("real_admin.ephemeral_session_minted", bool(real_cookie), f"user={args.admin_user}")
        except Exception as exc:
            check("real_admin.ephemeral_session_minted", False, str(exc)[:100])

    try:
        if real_cookie:
            # Request 1 without __Host-cw-verified hits PHP-FPM, populates cwrender:user + cwrender:menu, and sets grant cookie.
            h_rp, st_rp, t_rp, b_rp = fetch(args.host, args.uri, args.resolve, (f"Cookie: {real_cookie}",))
            grant_pair = ""
            for sc in h_rp.get("__set_cookies__", "").splitlines():
                if sc.startswith("__Host-cw-verified="):
                    grant_pair = sc.split(";", 1)[0].strip()
                    break
            check("real_admin.php_status_200", st_rp == 200 and "x-cw-render" not in h_rp, f"status={st_rp} ttfb={t_rp*1000:.1f}ms")
            check("real_admin.php_issued_grant", bool(grant_pair))
            if grant_pair:
                h_rr2, st_rr2, t_rr2, b_rr2 = fetch(
                    args.host, args.uri, args.resolve, (f"Cookie: {real_cookie}; {grant_pair}",)
                )
                check("real_admin.rust_header", st_rr2 == 200 and h_rr2.get("x-cw-render") == "mustache-user", f"got={h_rr2.get('x-cw-render')} ttfb={t_rr2*1000:.1f}ms")
                check("real_admin.private_no_store", "private, no-store" in h_rr2.get("cache-control", ""))
                if not args.quick:
                    dom_rp = dom_signature(b_rp)
                    dom_rr = dom_signature(b_rr2)
                    if dom_rp != dom_rr:
                        diff_lines = [
                            l for l in difflib.unified_diff(dom_rp, dom_rr, fromfile="admin-php", tofile="admin-rust", lineterm="", n=0)
                            if l.startswith(("+", "-")) and not l.startswith(("+++", "---"))
                        ]
                        check("deep.real_admin.dom_structural_parity", False, f"{len(diff_lines)} diffs; first: " + " | ".join(diff_lines[:6]))
                    else:
                        check("deep.real_admin.dom_structural_parity", True, f"{len(dom_rr)} identical DOM tokens")
                    rl_diffs = diff_json_dict(
                        extract_json_object(b_rr2, "RLCONF="),
                        extract_json_object(b_rp, "RLCONF="),
                        ignore_keys={"wgRequestId", "wgCSRFToken"},
                    )
                    check("deep.real_admin.full_rlconf_parity", len(rl_diffs) == 0, "; ".join(rl_diffs[:6]))
                    mod_r = extract_rl_modules(b_rr2)
                    mod_p = extract_rl_modules(b_rp)
                    check(
                        "deep.real_admin.rlpagemodules_parity",
                        mod_r == mod_p,
                        f"only_rust={sorted(mod_r - mod_p)} only_php={sorted(mod_p - mod_r)}",
                    )
    finally:
        if ephemeral_session_id:
            destroy_ephemeral_session(args.wiki, ephemeral_session_id)
            ephemeral_tid = hmac.new(key, f"session\n{args.host}\n{ephemeral_session_id}".encode(), hashlib.sha256).hexdigest()
            redis_cmd(
                args.redis_host,
                args.redis_port,
                "DEL",
                f"recent:{ephemeral_tid}",
                f"cwrender:user:{ephemeral_tid}",
                f"cwrender:menu:{ephemeral_tid}",
            )

    passed = sum(1 for _, ok, _ in results if ok)
    total = len(results)
    print(f"\nSummary: {passed}/{total} passed (anon_rust={t_ar*1000:.1f}ms, anon_php={t_ap*1000:.1f}ms, admin_rust={t_ur*1000:.1f}ms)")
    return 0 if passed == total else 1


if __name__ == "__main__":
    sys.exit(main())
