#!/bin/bash
# Stage services before publishing the rate.caddy import.
set -euo pipefail
cd "$(dirname "$0")"
root=/var/lib/cloudwiki-drop
install -d -m755 "$root"
install -m644 pressure.py /usr/local/libexec/cloudwiki-pressure.py
install -m644 pressure*.caddy "$root/"
bash pressure-policy.sh "$root"
chmod 644 "$root"/pressure{1,2,3}.yaml
install -m644 cloudwiki-pressure*.service /etc/systemd/system/
systemctl daemon-reload
units=(cloudwiki-pressure.service cloudwiki-pressure@{1,2,3}.service)
systemctl enable "${units[@]}"
systemctl restart "${units[@]}"
curl -fsS --retry 5 --retry-connrefused http://127.0.0.1:8940/status
for level in 1 2 3; do
    test "$(curl -sS --retry-connrefused -o /dev/null -w '%{http_code}' \
        -H 'X-Real-IP: 192.0.2.1' "http://127.0.0.1:894$level/check")" = 429
done
