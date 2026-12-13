# Architecture overview

OTT Platform is an existing multi-client streaming product organized as a
responsibility-based monorepo. `apps/api` is the Laravel modular monolith and
system of record; `apps/web`, `apps/admin`, and `apps/mobile` are separate
application runtimes. Laravel runs asynchronous queue workers and the scheduler. `compose.yaml` includes the local
development services and infrastructure subsystems. Production service
configuration is defined in `compose.production.yaml`.

Laravel owns authentication and authorization, accounts and profiles,
catalogue, subscriptions and payments, playback entitlement and session
authorization, notifications, settings, and persistence. The customer web
and mobile clients call Laravel APIs. The admin web uses its server-side BFF
to protect the backend credential boundary. Laravel queues handle asynchronous
application jobs and FFmpeg media processing; see the
[queue architecture](queue-architecture.md).

The system remains a modular monolith plus independently deployed clients. Do
not create new microservices or shared runtime packages without a concrete
ownership and compatibility need. Existing routes, response
formats, persisted data, roles, permissions, payment callbacks, queue names,
and installed client identifiers remain compatibility contracts.

The current public streaming brand is NOOR Islamic Cinema. Engineering
configuration uses OTT Platform defaults where safe; the existing Laravel
Settings module remains the configured branding source. See the per-app and
compatibility documents for implementation details and known gaps.
