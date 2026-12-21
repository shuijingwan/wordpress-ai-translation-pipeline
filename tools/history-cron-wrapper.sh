#!/bin/bash
# Runs under the existing production WordPress CLI Cron flock.
set -u
umask 077
b=$1
cd /data/wwwroot/www.shuijingwanwq.com || exit 2
/usr/local/php/bin/php wp-cron.php
rc=$?
if [[ ! -f "$b/history-cdn-complete.json" ]];then
    /usr/bin/python3 -u "$b/history-cdn-purge.py" "$b" ja >> "$b/history-cdn-runner.log" 2>&1 || printf '%s exact CDN operation pending review\n' "$(date -Is)" >> "$b/history-cdn-runner.log"
fi
/usr/bin/python3 -u "$b/history-cdn-purge.py" "$b" ja auto >> "$b/auto-cdn-runner.log" 2>&1 || printf '%s automatic exact CDN operation pending review\n' "$(date -Is)" >> "$b/auto-cdn-runner.log"
exit "$rc"
