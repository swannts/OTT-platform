#!/bin/sh
set -eu

if [ "${CUSTOMER_API_PREPARE_STORAGE:-false}" = "true" ]; then
    storage_root="${PUBLIC_STORAGE_PATH:-/var/www/html/storage/app/public}"
    for relative_path in users/image invoices; do
        directory="${storage_root}/${relative_path}"
        mkdir -p "$directory"
        chown -R customer-api:customer-api "$directory"
    done
fi

exec setpriv --reuid=customer-api --regid=customer-api --init-groups "$@"
