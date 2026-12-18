#!/bin/bash
# Run as root after installing the pinned Anubis binary.
set -euo pipefail
cd "$(dirname "$0")"
install -d -m755 /var/lib/cloudwiki-drop
install -m644 rate.yaml rate.caddy /var/lib/cloudwiki-drop/
install -m644 rate.py /usr/local/libexec/cloudwiki-rate.py
install -m644 cloudwiki-rate-*.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable cloudwiki-rate-{redis,anubis,counter}.service
systemctl start cloudwiki-rate-redis.service
systemctl restart cloudwiki-rate-{anubis,counter}.service
curl -fsS --retry 5 --retry-connrefused -o /dev/null -H 'X-Real-IP: 192.0.2.1' \
    http://127.0.0.1:8925/.within.website/x/cmd/anubis/api/check
test "$(curl --compressed --retry 5 --retry-connrefused -sS -o /dev/null -w '%{http_code}' \
    -H 'X-Real-IP: 192.0.2.1' http://127.0.0.1:8926/check)" = 429
install -m644 refresh.py /usr/local/libexec/cloudwiki-drop.py
systemctl start cloudwiki-drop-refresh.service
bash install-crawlers.sh
# The generated DROP snippet may be identical even when its rate import changes.
if grep -qF 'import /var/lib/cloudwiki-drop/check.caddy' /etc/cloudwiki/caddy/wiki.caddy; then
    systemctl reload cloudwiki-caddy
fi
