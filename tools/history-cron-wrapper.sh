#!/bin/bash
# The external flock owns the entire WP-Cron run. Ignore the legacy directory argument.
set -u
umask 077
cd /data/wwwroot/www.shuijingwanwq.com || exit 2
exec /usr/local/php/bin/php wp-cron.php
