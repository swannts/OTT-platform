mod config;
mod domains;
mod http;
mod routes;

use sqlx::{mysql::MySqlPoolOptions, MySqlPool};
use std::error::Error;

#[derive(Clone)]
struct AppState {
    db: MySqlPool,
    frontend_url: String,
    public_api_origin: String,
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn Error>> {
    let config = config::Config::from_env()?;
    let db = MySqlPoolOptions::new()
        .max_connections(10)
        .connect(&config.database_url)
        .await?;
    let state = AppState {
        db,
        frontend_url: config.frontend_url,
        public_api_origin: config.public_api_origin,
    };
    let app = routes::api(state);
    let listener = tokio::net::TcpListener::bind(config.listen_addr).await?;
    axum::serve(listener, app)
        .with_graceful_shutdown(async { let _ = tokio::signal::ctrl_c().await; })
        .await?;
    Ok(())
}
