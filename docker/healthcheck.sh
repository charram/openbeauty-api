#!/bin/sh
set -eu
# Tests Nginx + PHP-FPM + Laravel bootstrap. Database health is tested separately.
exec curl --fail --silent --show-error --max-time 4 \
    "http://127.0.0.1:${PORT:-10000}/up" > /dev/null
