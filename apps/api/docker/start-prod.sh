#!/bin/bash
set -euo pipefail

echo "Validating nginx configuration..."
nginx -t

echo "Starting PHP-FPM..."
php-fpm -D

echo "Starting nginx..."
exec nginx -g 'daemon off;'
