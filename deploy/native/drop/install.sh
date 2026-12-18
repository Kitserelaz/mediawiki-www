#!/bin/bash
# Run from the native production checkout as root.
set -euo pipefail
cd "$(dirname "$0")"
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
version=1.29.0
name=anubis-$version-linux-amd64
curl --proto '=https' --proto-redir '=https' -fsSL "https://github.com/TecharoHQ/anubis/releases/download/v$version/$name.tar.gz" -o "$work/archive"
echo "c61c51446172c246a561f454be393c5652097151162fe7a383db9ce66ab2f205  $work/archive" | sha256sum -c -
tar -xOf "$work/archive" "$name/bin/anubis" > "$work/anubis"
install -m755 "$work/anubis" /usr/local/libexec/cloudwiki-anubis
install -m644 refresh.py /usr/local/libexec/cloudwiki-drop.py
install -m644 cloudwiki-*.service cloudwiki-*.timer /etc/systemd/system/
systemctl daemon-reload
systemctl start cloudwiki-drop-refresh.service
systemctl enable --now cloudwiki-anubis.service cloudwiki-drop-refresh.timer
wiki=/etc/cloudwiki/caddy/wiki.caddy
if ! grep -qF 'import /var/lib/cloudwiki-drop/check.caddy' "$wiki"; then
    grep -qxF '        import /var/lib/cloudwiki/native-maintenance.caddy' "$wiki"
    cp -p "$wiki" "$work/wiki"
    sed -i '\|^        import /var/lib/cloudwiki/native-maintenance.caddy$|a\        import /var/lib/cloudwiki-drop/check.caddy' "$wiki"
    if ! systemctl reload cloudwiki-caddy; then
        cp -p "$work/wiki" "$wiki"
        exit 1
    fi
fi
