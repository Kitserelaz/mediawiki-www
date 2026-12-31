#!/bin/bash
# Run as root after installing the pinned Anubis binary.
set -euo pipefail
cd "$(dirname "$0")"
install -m755 "${1:-counter/target/release/cloudwiki-rate}" /usr/local/libexec/cloudwiki-rate.next
mv -f /usr/local/libexec/cloudwiki-rate.next /usr/local/libexec/cloudwiki-rate
key=/etc/cloudwiki/secrets/recent-key
if [[ ! -e "$key" ]]; then
    temporary=$(mktemp "$key.XXXXXX")
    head -c 32 /dev/urandom > "$temporary"
    chown root:www-data "$temporary"
    chmod 0640 "$temporary"
    ln "$temporary" "$key"
    rm "$temporary"
fi
test "$(wc -c < "$key")" -eq 32
install -d -m755 /var/lib/cloudwiki-drop
bash install-login.sh
bash install-pressure.sh
install -m644 rate.yaml recent-changes.yaml rate.caddy /var/lib/cloudwiki-drop/
install -m644 cloudwiki-rate-*.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable cloudwiki-rate-{redis,anubis,counter,recent-changes}.service
systemctl start cloudwiki-rate-redis.service
systemctl restart cloudwiki-rate-{anubis,counter,recent-changes}.service
curl -fsS --retry 5 --retry-connrefused -o /dev/null -H 'X-Real-IP: 192.0.2.1' \
    http://127.0.0.1:8925/.within.website/x/cmd/anubis/api/check
test "$(curl --compressed --retry 5 --retry-connrefused -sS -o /dev/null -w '%{http_code}' \
    -H 'X-Real-IP: 192.0.2.1' http://127.0.0.1:8926/check)" = 429
test "$(curl --compressed --retry 5 --retry-connrefused -sS -o /dev/null -w '%{http_code}' \
    -H 'X-Real-IP: 192.0.2.1' http://127.0.0.1:8928/check)" = 418
install -m644 refresh.py /usr/local/libexec/cloudwiki-drop.py
systemctl start cloudwiki-drop-refresh.service
bash install-crawlers.sh
# The generated DROP snippet may be identical even when its rate import changes.
if grep -qF 'import /var/lib/cloudwiki-drop/check.caddy' /etc/cloudwiki/caddy/wiki.caddy; then
    systemctl reload cloudwiki-caddy
fi
