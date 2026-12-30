#!/bin/sh
set -eu
cd "$(dirname "$0")"
if [ "${1:-}" != "" ]; then
    install -m755 "$1" /usr/local/libexec/cloudwiki-render.next
    mv /usr/local/libexec/cloudwiki-render.next /usr/local/libexec/cloudwiki-render
fi
install -m644 cloudwiki-render.service /etc/systemd/system/
install -m644 cloudwiki-render-warmer.service /etc/systemd/system/
install -m644 cloudwiki-render-warmer.timer /etc/systemd/system/
systemctl daemon-reload
systemctl enable cloudwiki-render.service
if [ "${1:-}" != "" ]; then
    systemctl restart cloudwiki-render.service
fi
systemctl enable --now cloudwiki-render-warmer.timer
systemctl restart cloudwiki-render-warmer.timer
