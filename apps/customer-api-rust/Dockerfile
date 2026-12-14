FROM rust:1.100-slim AS development

RUN apt-get update \
    && apt-get install -y --no-install-recommends build-essential pkg-config libssl-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . .
CMD ["cargo", "run"]

FROM development AS builder
RUN cargo build --locked --release

FROM debian:trixie-slim AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --system --uid 10001 --home-dir /app --create-home customer-api

WORKDIR /app
COPY --from=builder --chown=customer-api:customer-api /app/target/release/customer-api-rust /app/customer-api-rust
COPY docker/entrypoint.sh /usr/local/bin/customer-api-entrypoint
RUN chmod 0755 /usr/local/bin/customer-api-entrypoint
EXPOSE 8000
ENTRYPOINT ["/usr/local/bin/customer-api-entrypoint"]
CMD ["/app/customer-api-rust"]
