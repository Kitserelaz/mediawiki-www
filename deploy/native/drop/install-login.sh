#!/bin/bash
# Run as root on the native farm with the existing rate services installed.
set -euo pipefail
cd "$(dirname "$0")"
/usr/bin/python3 -I -c 'import aiohttp.web'
install -m644 dronebl.py /usr/local/libexec/cloudwiki-dronebl.py
install -m644 login.yaml login-browser.yaml /var/lib/cloudwiki-drop/
install -m644 cloudwiki-login-*.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable cloudwiki-login-{anubis,dronebl,browser}.service
systemctl restart cloudwiki-login-{anubis,dronebl,browser}.service
test "$(curl --retry 5 --retry-connrefused -sS -o /dev/null -w '%{http_code}' \
    -H 'X-Real-IP: 192.0.2.1' http://127.0.0.1:8934/check)" = 204
test "$(curl --retry 5 --retry-connrefused -sS -o /dev/null -w '%{http_code}' \
    -H 'X-Real-IP: 192.0.2.1' http://127.0.0.1:8932/check)" = 403
test "$(curl --retry 5 --retry-connrefused -sS -o /dev/null -w '%{http_code}' \
    -H 'X-Real-IP: 192.0.2.1' http://127.0.0.1:8935/check)" = 418
