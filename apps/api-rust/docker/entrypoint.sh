#!/bin/sh
set -eu

if [ "${CUSTOMER_API_PREPARE_STORAGE:-false}" = "true" ]; then
    storage_root="${PUBLIC_STORAGE_PATH:-/var/www/html/storage/app/public}"
    for relative_path in users/image invoices; do
        directory="${storage_root}/${relative_path}"
        mkdir -p "$directory"
        chown -R api-rust:api-rust "$directory"
    done
fi

exec setpriv --reuid=api-rust --regid=api-rust --init-groups "$@"
