#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
install -m644 rate.yaml /var/lib/cloudwiki-drop/rate-base.yaml
install -m644 recent-changes.yaml /var/lib/cloudwiki-drop/recent-changes-base.yaml
install -m644 crawlers.py /usr/local/libexec/cloudwiki-crawlers.py
install -m644 cloudwiki-crawlers.{service,timer} /etc/systemd/system/
systemctl daemon-reload
systemctl start cloudwiki-crawlers.service
systemctl enable --now cloudwiki-crawlers.timer
