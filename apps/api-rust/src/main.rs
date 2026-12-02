mod blogs;
mod pages;
mod response;
mod shorts;

use axum::{routing::get, Router};
use sqlx::{mysql::MySqlPoolOptions, MySqlPool};
use std::{env, error::Error};

#[derive(Clone)]
struct AppState {
    db: MySqlPool,
    frontend_url: String,
    public_api_origin: String,
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn Error>> {
    let db = MySqlPoolOptions::new()
        .max_connections(10)
        .connect(&env::var("DATABASE_URL")?)
        .await?;
    let state = AppState {
        db,
        frontend_url: env::var("FRONTEND_URL")?.trim_end_matches('/').to_owned(),
        public_api_origin: env::var("PUBLIC_API_ORIGIN").unwrap_or_else(|_| "http://127.0.0.1:8010".into()),
    };
    let app = Router::new()
        .route("/api/page-list", get(pages::index))
        .route("/api/v3/pages/{slug}", get(pages::details))
        .route("/api/v3/blog-categories", get(blogs::categories))
        .route("/api/v3/blogs", get(blogs::index))
        .route("/api/v3/blogs/{key}", get(blogs::show))
        .route("/api/short-drama-config", get(shorts::config))
        .with_state(state);
    let address = env::var("LISTEN_ADDR").unwrap_or_else(|_| "127.0.0.1:8010".into());
    let listener = tokio::net::TcpListener::bind(address).await?;
    axum::serve(listener, app)
        .with_graceful_shutdown(async { let _ = tokio::signal::ctrl_c().await; })
        .await?;
    Ok(())
}
