# Monorepo structure

```text
apps/
  api/       Laravel modular monolith and APIs
  web/       Next.js customer website
  admin/     Next.js administrative portal and BFF
  mobile/    Flutter mobile and TV client
  worker/    Go queue and media worker
compose.yaml                 Local Compose entry point
compose.override.yaml        Automatically loaded development settings
infra/{database,cache,messaging,search}/compose.yaml
                             Included local infrastructure subsystems
docs/architecture/          Architecture, boundaries, migration records
scripts/                     Operational and development scripts
```

Application-specific lockfiles, migrations, tests, assets, and configuration
remain inside their owning application. Root-level `packages/` or additional
`infrastructure/` subtrees are introduced only when they contain real shared
functionality; the current Laravel APIs and deployment files already provide
the necessary cross-application boundaries.

Persistent Docker volumes are owned by their infrastructure Compose files.
Keep application-relative paths in scripts and container build contexts
aligned with the `apps/` layout. Do not remove or rename a volume to make names
look uniform. A production runtime Compose file is currently not included.
