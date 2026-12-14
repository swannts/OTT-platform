use super::{repositories::GenreRepository, requests::GenreFilters};

pub(super) async fn list(filters: &GenreFilters) -> laravel::Result<serde_json::Value> {
    let page = GenreRepository::default().published(filters).await?;
    serde_json::to_value(page.map(super::resources::GenreResource::from)).map_err(Into::into)
}
