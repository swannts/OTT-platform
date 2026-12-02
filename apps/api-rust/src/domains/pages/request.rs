use serde::Deserialize;
#[derive(Deserialize)]
pub struct Pagination {
    per_page: Option<String>,
    page: Option<String>,
}

impl Pagination {
    pub fn window(&self) -> (u64, u64) {
        let limit = positive_integer(self.per_page.as_deref(), 10);
        let page = positive_integer(self.page.as_deref(), 1);
        (limit, (page - 1).saturating_mul(limit))
    }
}
fn positive_integer(raw: Option<&str>, default: u64) -> u64 {
    raw.and_then(|value| value.trim().parse().ok())
        .filter(|value| *value > 0)
        .unwrap_or(default)
}
