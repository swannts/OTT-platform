use super::{bunny, drm};
use laravel::db::{self, col};

#[derive(db::FromRow)]
struct PlaybackAsset {
    status: String,
    quality_status: Option<String>,
    processing_provider: Option<String>,
    drm_required: Option<i64>,
    metadata: Option<String>,
}

pub(super) struct Delivery {
    pub(super) bunny: bool,
    pub(super) license: Option<drm::LicenseConfig>,
}

pub(super) enum Unavailable {
    Missing,
    Unapproved,
    Bunny,
    Packaging,
}

pub(super) async fn resolve(
    asset_id: i64,
    access: Option<&str>,
    format: &str,
) -> laravel::Result<Result<Delivery, Unavailable>> {
    let Some(asset) = db::table("media_assets")
        .select([
            "status",
            "quality_status",
            "processing_provider",
            "drm_required",
            "CAST(metadata AS CHAR) as metadata",
        ])
        .filter(col("id").eq(asset_id))
        .filter(col("deleted_at").is_null())
        .first::<PlaybackAsset>()
        .await?
    else {
        return Ok(Err(Unavailable::Missing));
    };
    if asset.status != "ready" || asset.quality_status.as_deref() != Some("approved") {
        return Ok(Err(Unavailable::Unapproved));
    }
    let provider = asset.processing_provider.as_deref();
    let bunny = provider.is_some_and(|name| name.eq_ignore_ascii_case("bunny"));
    if bunny && !bunny::bunny_is_configured().await? {
        return Ok(Err(Unavailable::Bunny));
    }
    let license = if drm::required(asset.drm_required.unwrap_or_default() != 0, access) {
        let Some(config) = drm::LicenseConfig::configured(asset.metadata.as_deref(), format, provider) else {
            return Ok(Err(Unavailable::Packaging));
        };
        Some(config)
    } else {
        None
    };
    Ok(Ok(Delivery { bunny, license }))
}
