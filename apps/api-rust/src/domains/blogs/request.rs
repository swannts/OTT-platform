use axum::http::HeaderMap;
use serde::Deserialize;
#[derive(Deserialize, Default)]
pub struct Language {
    lang: Option<String>,
    locale: Option<String>,
}

pub(super) fn bengali(headers: &HeaderMap, query: &Language) -> bool {
    let explicit = ["app-locale", "global-localization", "x-locale"].iter()
        .find_map(|key| headers.get(*key).and_then(|value| value.to_str().ok()))
        .or(query.lang.as_deref()).or(query.locale.as_deref());
    if let Some(locale) = explicit {
        return locale.trim().eq_ignore_ascii_case("bn");
    }
    headers.get("accept-language").and_then(|value| value.to_str().ok())
        .and_then(|value| value.trim().get(..2))
        .is_some_and(|code| code.eq_ignore_ascii_case("bn"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn explicit_locale_overrides_browser_preference() {
        let mut headers = HeaderMap::new();
        headers.insert("accept-language", "bn-BD,en;q=0.5".parse().unwrap());
        assert!(bengali(&headers, &Language::default()));
        headers.insert("app-locale", "en".parse().unwrap());
        assert!(!bengali(&headers, &Language::default()));
    }
}

#[derive(Deserialize)]
pub struct Listing {
    #[serde(flatten)]
    pub(super) language: Language,
    pub(super) category: Option<String>,
    pub(super) featured: Option<String>,
    pub(super) search: Option<String>,
    pub(super) tag: Option<String>,
    per_page: Option<String>,
    page: Option<String>,
}

impl Listing {
 pub fn pagination(&self) -> (u64,u64) {
    let per_page = self.per_page.as_deref()
        .map_or(9, |value| value.parse::<i64>().unwrap_or_default().clamp(1, 50)) as u64;
    let page = self.page.as_deref().and_then(|value| value.parse::<u64>().ok())
        .unwrap_or(1).clamp(1, i64::MAX as u64);
    (page, per_page)
 }
}
