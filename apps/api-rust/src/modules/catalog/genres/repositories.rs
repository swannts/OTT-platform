use laravel::db::{self, col};

use super::{models::GenreRecord, requests::GenreFilters};

#[derive(Default)]
pub(super) struct GenreRepository;

impl GenreRepository {
    pub async fn published(
        &self,
        filters: &GenreFilters,
    ) -> laravel::Result<laravel::pagination::Paginator<GenreRecord>> {
        let per_page = u64::from(filters.per_page.clamp(1, 100));
        let search = filters.search.as_deref().map(str::trim).filter(|term| !term.is_empty());

        let mut query = db::table("genres")
            .select(["id", "name", "name_bn", "file_url", "status"])
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null());

        if let Some(search) = search {
            query = query.filter(col("name").like(format!("%{search}%")));
        }

        query
            .order_by(col("updated_at").desc())
            .order_by(col("id").desc())
            .paginate::<GenreRecord>(per_page)
            .await
    }
}
