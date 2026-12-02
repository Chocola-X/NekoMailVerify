#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
fixture=$(realpath .runtime)
cp fixture-opcache.php "$fixture/site/fixture-opcache.php"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=127.0.0.1' \
  -addext 'subjectAltName=IP:127.0.0.1' -keyout "$fixture/tls-test.key" -out "$fixture/tls-test.crt" 2>/dev/null
cat > "$fixture/fpm.conf" <<CONFIG
[global]
pid = $fixture/fpm.pid
error_log = $fixture/fpm.log
daemonize = no
[fixture]
listen = 127.0.0.1:18667
pm = static
pm.max_children = 4
pm.status_path = /fixture-fpm-status
pm.status_listen = 127.0.0.1:18668
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $fixture/fpm-php.log
php_admin_value[openssl.cafile] = $fixture/tls-test.crt
CONFIG
cat > "$fixture/nginx.conf" <<CONFIG
pid $fixture/nginx.pid;
error_log $fixture/nginx.log;
daemon off;
events { worker_connections 256; }
http {
  include /etc/nginx/mime.types;
  access_log off;
  client_body_temp_path $fixture/nginx-client;
  proxy_temp_path $fixture/nginx-proxy;
  fastcgi_temp_path $fixture/nginx-fcgi;
  uwsgi_temp_path $fixture/nginx-uwsgi;
  scgi_temp_path $fixture/nginx-scgi;
  server {
    listen 127.0.0.1:18665 ssl;
    ssl_certificate $fixture/tls-test.crt;
    ssl_certificate_key $fixture/tls-test.key;
    root $fixture/site;
    index index.php;
    location / { try_files \$uri \$uri/ /index.php?\$args; }
    location = /fixture-fpm-status {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
      fastcgi_pass 127.0.0.1:18668;
    }
    location ~ \\.php\$ {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
      fastcgi_pass 127.0.0.1:18667;
    }
  }
}
CONFIG
