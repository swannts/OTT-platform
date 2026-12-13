use std::path::Path;

pub fn public_asset_url(raw: Option<String>, page_type: &str, asset_type: &str) -> Option<String> {
    let Some(raw) = raw else {
        return fallback_url(asset_type);
    };
    let raw = raw.trim().to_owned();
    if raw.is_empty() {
        return fallback_url(asset_type);
    }
    if raw.starts_with("https://") || raw.starts_with("http://") {
        return Some(raw);
    }

    let Some(file_name) = raw.rsplit('/').next().map(str::trim) else {
        return fallback_url(asset_type);
    };
    if file_name.is_empty() || file_name == "." || file_name == ".." {
        return fallback_url(asset_type);
    }

    let storage = if asset_type == "subtitle" {
        "local".to_owned()
    } else {
        std::env::var("ACTIVE_STORAGE").unwrap_or_else(|_| "local".to_owned())
    };
    if storage == "bunny" {
        let Ok(base) = std::env::var("BUNNY_PULL_ZONE") else {
            return fallback_url(asset_type);
        };
        return Some(format!(
            "{}/{}/{}/{}",
            base.trim_end_matches('/'),
            page_type,
            asset_type,
            file_name
        ));
    }
    if storage != "local" {
        let Ok(base) = std::env::var("DO_SPACES_URL").or_else(|_| std::env::var("AWS_URL")) else {
            return fallback_url(asset_type);
        };
        return Some(format!(
            "{}/{}/{}/{}",
            base.trim_end_matches('/'),
            page_type,
            asset_type,
            file_name
        ));
    }

    let storage_root =
        std::env::var("PUBLIC_STORAGE_PATH").unwrap_or_else(|_| "/var/www/html/storage/app/public".to_owned());
    let relative = if page_type == "subtitles" {
        Path::new("subtitles").join(file_name)
    } else {
        Path::new(page_type).join(asset_type).join(file_name)
    };
    if !Path::new(&storage_root).join(&relative).is_file() {
        return fallback_url(asset_type);
    }

    let Ok(app_url) = public_asset_base_url() else {
        return fallback_url(asset_type);
    };
    let relative_url = relative.to_string_lossy().replace('\\', "/");
    Some(format!("{}/storage/{}", app_url.trim_end_matches('/'), relative_url))
}

fn default_image_url() -> Option<String> {
    public_asset_base_url().ok().map(|url| default_image_url_from(&url))
}

fn public_asset_base_url() -> Result<String, std::env::VarError> {
    std::env::var("PUBLIC_ASSET_BASE_URL").or_else(|_| std::env::var("APP_URL"))
}

fn default_image_url_from(app_url: &str) -> String {
    format!("{}/default-image/Default-Image.jpg", app_url.trim_end_matches('/'))
}

fn fallback_url(asset_type: &str) -> Option<String> {
    if asset_type == "subtitle" {
        None
    } else {
        default_image_url()
    }
}

#[cfg(test)]
mod tests {
    use super::public_asset_url;

    #[test]
    fn remote_assets_are_returned_without_rewriting() {
        assert_eq!(
            public_asset_url(Some("https://cdn.example/poster.jpg".into()), "movie", "image"),
            Some("https://cdn.example/poster.jpg".into())
        );
    }

    #[test]
    fn empty_asset_values_use_a_configured_default_image() {
        assert_eq!(
            super::default_image_url_from("https://api.example/"),
            "https://api.example/default-image/Default-Image.jpg"
        );
    }
}
