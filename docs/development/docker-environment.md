# Docker Compose environment

The local project has one Compose-facing environment file at the repository
root: `.env`. Copy `.env.example` there when needed, then use the root file to
configure ports, application URLs, database access, cache, queue, search,
worker behavior, web/admin settings, and optional integrations.

Compose reads the root file automatically for `${VARIABLE}` substitutions.
The API service also loads the root file as an environment file, so Laravel
application settings and secrets are available there. Explicit Compose values
override matching file values for Docker service addresses and local URLs. The
web and admin services receive only their selected frontend settings; API,
database, Bunny, payment, and other backend secrets are not forwarded to them.
The worker receives its own queue, database, Redis, storage, and transcode
settings.

Start the stack after editing the root file:

```bash
docker compose up --build -d
```

After changing environment values for an already-created service, recreate
that service so Docker applies the new environment. For example:

```bash
docker compose up -d --force-recreate api worker web admin
```

Do not use the local `.env` for production. Production inputs are documented
separately in `.env.production.example` and should be supplied through the
deployment secret manager. Keep all populated environment files out of Git.
