#!/bin/sh
# Start php-fpm in the background, then run nginx in the foreground so the container stays up
# while nginx is serving. If php-fpm dies, requests fail with 502 and the health check reports it.
set -e

php-fpm -D
exec nginx -g 'daemon off;'
