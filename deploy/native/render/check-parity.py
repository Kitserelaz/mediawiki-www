#!/usr/bin/env python3
"""Automated live parity checker for cloudwiki-render (Rust Mustache vs native PHP).

Usage on production:
    sudo -n python3 /var/www/deploy/native/render/check-parity.py
    sudo -n python3 /var/www/deploy/native/render/check-parity.py --host meta.nozomi.wiki --uri /w/Main_Page
"""

import argparse
import hashlib
import hmac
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
    for line in raw.splitlines():
        if line.startswith("__CURL__ "):
            parts = line.split()
            status = int(parts[1])
            ttfb = float(parts[2])
        elif ":" in line and not line.startswith("HTTP/"):
            k, v = line.split(":", 1)
            hdrs[k.strip().lower()] = v.strip()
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


def make_grant_cookie(key: bytes, host: str, tid: str, ttl: int = 60) -> str:
    exp = int(time.time()) + ttl
    payload = f"{exp}.{tid}"
    sig = hmac.new(key, f"recent-v1\n{host}\n{payload}".encode(), hashlib.sha256).hexdigest()
    return f"__Host-cw-verified={payload}.{sig}"


def main() -> int:
    ap = argparse.ArgumentParser(description="Verify cloudwiki-render parity against native PHP.")
    ap.add_argument("--host", default="meta.nozomi.wiki")
    ap.add_argument("--uri", default="/w/Terms_of_Use")
    ap.add_argument("--resolve", default="127.0.0.1")
    ap.add_argument("--redis-host", default="127.0.0.1")
    ap.add_argument("--redis-port", type=int, default=16381)
    ap.add_argument("--key-file", default="/etc/cloudwiki/secrets/recent-key")
    ap.add_argument("--render-sock", default="/run/cloudwiki-render/assemble.sock")
    ap.add_argument("--purge-first", action="store_true")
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

        if 'id="ca-viewsource"' in b_ap:
            check(
                "admin.merged_edit_replaces_viewsource",
                'id="ca-ve-edit"' in b_ur and 'id="ca-edit"' in b_ur and 'id="ca-viewsource"' not in b_ur,
            )

        pd, pm, pp, pw, pr = (
            b_ur.find('id="ca-delete"'),
            b_ur.find('id="ca-move"'),
            b_ur.find('id="ca-protect"'),
            b_ur.find('id="ca-unwatch"'),
            b_ur.find('id="ca-purge"'),
        )
        check("admin.cactions_order", 0 < pd < pm < pp < pw < pr, f"pos=({pd},{pm},{pp},{pw},{pr})")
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

    passed = sum(1 for _, ok, _ in results if ok)
    total = len(results)
    print(f"\nSummary: {passed}/{total} passed (anon_rust={t_ar*1000:.1f}ms, anon_php={t_ap*1000:.1f}ms, admin_rust={t_ur*1000:.1f}ms)")
    return 0 if passed == total else 1


if __name__ == "__main__":
    sys.exit(main())
