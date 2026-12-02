use std::env::{self, VarError};

pub struct Config {
    pub database_url: String,
    pub frontend_url: String,
    pub public_api_origin: String,
    pub listen_addr: String,
}

impl Config {
    pub fn from_env() -> Result<Self, VarError> {
        let listen_addr = env::var("LISTEN_ADDR").unwrap_or_else(|_| "127.0.0.1:8010".into());
        Ok(Self {
            database_url: env::var("DATABASE_URL")?,
            frontend_url: env::var("FRONTEND_URL")?.trim_end_matches('/').to_owned(),
            public_api_origin: env::var("PUBLIC_API_ORIGIN")
                .unwrap_or_else(|_| "http://127.0.0.1:8010".into()),
            listen_addr,
        })
    }
}
