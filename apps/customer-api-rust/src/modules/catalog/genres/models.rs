use laravel::db;

/// Database projection used by the public genre listing.
#[derive(db::FromRow)]
pub(super) struct GenreRecord {
    pub id: String,
    pub name: String,
    pub name_bn: Option<String>,
    pub file_url: Option<String>,
    pub status: i64,
}
