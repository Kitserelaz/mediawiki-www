#!/bin/bash
set -eu
for level in 1 2 3; do
    sed "s/hourly-limit/pressure-$level/;s/difficulty: 4/difficulty: $level/" rate.yaml > "$1/pressure$level.yaml"
done
