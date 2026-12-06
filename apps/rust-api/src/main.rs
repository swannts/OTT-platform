use ott_rust_api::{router, AppState};
use sqlx::mysql::{MySqlConnectOptions, MySqlPoolOptions};

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    tracing_subscriber::fmt()
        .with_env_filter(
            tracing_subscriber::EnvFilter::try_from_default_env().unwrap_or_else(|_| "info".into()),
        )
        .init();

    let bind = std::env::var("RUST_API_BIND").unwrap_or_else(|_| "127.0.0.1:8080".to_owned());
    let db_host = std::env::var("DB_HOST").unwrap_or_else(|_| "127.0.0.1".to_owned());
    let db_port = std::env::var("DB_PORT")
        .unwrap_or_else(|_| "3306".to_owned())
        .parse()?;
    let db_name = std::env::var("DB_DATABASE")?;
    let db_user = std::env::var("DB_USERNAME")?;
    let db_password = std::env::var("DB_PASSWORD").unwrap_or_default();
    let options = MySqlConnectOptions::new()
        .host(&db_host)
        .port(db_port)
        .database(&db_name)
        .username(&db_user)
        .password(&db_password);
    let pool = MySqlPoolOptions::new()
        .max_connections(10)
        .connect_with(options)
        .await?;
    let listener = tokio::net::TcpListener::bind(&bind).await?;
    tracing::info!(%bind, "Rust API listening");
    axum::serve(listener, router(AppState { pool }))
        .with_graceful_shutdown(async {
            let _ = tokio::signal::ctrl_c().await;
        })
        .await?;
    Ok(())
}
