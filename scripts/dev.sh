#!/usr/bin/env bash

set -Eeuo pipefail

ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$ROOT_DIR/.env"
COMPOSE_FILE="$ROOT_DIR/compose.yaml"
COMPOSE_OVERRIDE_FILE="$ROOT_DIR/compose.override.yaml"

if ! command -v docker >/dev/null 2>&1; then
  printf 'Error: Docker is not installed or is not available on PATH.\n' >&2
  exit 1
fi

if ! docker compose version >/dev/null 2>&1; then
  printf 'Error: Docker Compose is unavailable. Install the Docker Compose plugin.\n' >&2
  exit 1
fi

if [[ ! -f "$ENV_FILE" ]]; then
  if [[ ! -f "$ROOT_DIR/.env.example" ]]; then
    printf 'Error: root .env and .env.example are both missing.\n' >&2
    exit 1
  fi

  cp -- "$ROOT_DIR/.env.example" "$ENV_FILE"
  printf 'Created root .env from .env.example. Review local settings before continuing.\n'
fi

compose=(
  docker compose
  --env-file "$ENV_FILE"
  --file "$COMPOSE_FILE"
  --file "$COMPOSE_OVERRIDE_FILE"
)

printf 'Validating development Compose configuration...\n'
"${compose[@]}" config --quiet

printf 'Starting the development stack...\n'
"${compose[@]}" up -d

printf '\nDevelopment services:\n'
"${compose[@]}" ps

printf '\nOpen the customer site, admin portal, and API at the ports configured in the root .env.\n'
