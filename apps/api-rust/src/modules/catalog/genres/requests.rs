/// Query parameters accepted by the public genre listing endpoint.
#[laravel::query]
pub struct GenreFilters {
    pub search: Option<String>,
    #[default = 10]
    pub per_page: u32,
}
