#!/usr/bin/env bash
# In a server's container (see benchmarks/servers.sh): creates a tenant, key and field policy in the
# database (tests/web/setup.php), then runs one server of tests/servers on port 18110 in the
# foreground. Its `?engine` page protects and opens a field with the database on each request.
# Usage: serve.sh fpm|frankenphp|swoole|workerman|amphp
set -euo pipefail
cd /app
eval "$(php -d ffi.enable=1 tests/web/setup.php shell)"
case $1 in
  workerman) exec php tests/servers/workerman.php start ;;
  swoole) exec php tests/servers/swoole.php ;;
  amphp) exec php tests/servers/amphp.php ;;
  frankenphp) exec frankenphp run --config tests/servers/Caddyfile ;;
  fpm)
    # nginx in front of 4 PHP-FPM children; each request runs benchmarks/servers/fpm-engine.php.
    dir=$(mktemp -d); chmod 755 "$dir"
    {
      printf '%s\n' '[global]' "error_log = $dir/fpm.log" 'daemonize = yes' '[www]' 'user = www-data' \
        'listen = 127.0.0.1:18100' 'pm = static' 'pm.max_children = 4' "env[PQCA_LIBRARY] = \"$PQCA_LIBRARY\""
      # PHP-FPM clears the environment of its workers: pass the settings from setup.php.
      for name in $(compgen -e | grep '^PQCA_WEB_'); do printf 'env[%s] = "%s"\n' "$name" "${!name}"; done
    } >"$dir/fpm.conf"
    php-fpm -y "$dir/fpm.conf" -d ffi.enable=preload -d opcache.enable=1 \
      -d opcache.preload=/app/preload.php -d opcache.preload_user=www-data
    cat >"$dir/nginx.conf" <<CONF
daemon off;
worker_processes 2;
pid $dir/nginx.pid;
error_log $dir/nginx.log;
events { worker_connections 4096; }
http {
  access_log off;
  client_body_temp_path $dir/body; proxy_temp_path $dir/proxy; fastcgi_temp_path $dir/fastcgi;
  uwsgi_temp_path $dir/uwsgi; scgi_temp_path $dir/scgi;
  server {
    listen 18110 backlog=4096;
    location / {
      fastcgi_pass 127.0.0.1:18100;
      fastcgi_param REQUEST_METHOD \$request_method;
      fastcgi_param QUERY_STRING \$query_string;
      fastcgi_param SCRIPT_FILENAME /app/benchmarks/servers/fpm-engine.php;
    }
  }
}
CONF
    exec nginx -c "$dir/nginx.conf" ;;
  *) exit 2 ;;
esac
