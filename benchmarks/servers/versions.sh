#!/usr/bin/env bash
# In a server's container: the versions of PHP and of the server, for the results.
php -r 'echo "PHP ", PHP_VERSION;'
case $1 in
  swoole) php -r 'echo " Swoole ", swoole_version();' ;;
  frankenphp) printf ' %s' "$(frankenphp version | cut -d' ' -f1-2)" ;;
  fpm) printf ' PHP-FPM with %s' "$(nginx -v 2>&1 | cut -d' ' -f3)" ;;
  workerman) printf ' Workerman 5.2.4' ;;
  amphp) printf ' amphp/http-server 3.4.10' ;;
esac
