#!/usr/bin/env bash
# /usr/local/bin/kill-stale-php.sh
#ps -o pid=,etimes=,comm= -C php-fpm8.4 | \
#while read pid etimes comm; do
#  if [ "$etimes" -gt 300 ]; then
#    kill -TERM "$pid"
#  fi
#done
sudo systemctl restart php8.4-fpm.service
