#!/bin/sh
set -eu

cd reporter_stage

exec /usr/bin/php -r '
  parse_str($argv[1], $_GET);
  require "bc2usersync.php";
' 'action=cron&delta=1&token=fa1944cbf96c02f1a1218f73f9ba4cec658d7af3519d1be163a47e439625dbc4'
