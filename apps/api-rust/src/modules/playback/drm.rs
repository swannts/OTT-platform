// Issue only short-lived playback claims. The existing Laravel license broker
// independently checks the Sanctum device, current session and entitlement.
use base64::{Engine, engine::general_purpose::URL_SAFE_NO_PAD};
use hmac::{Hmac, KeyInit, Mac};
use serde_json::{Value, json};
use sha2::Sha256;

pub(super) struct LicenseConfig {
    provider: String,
    certificate_url: Option<String>,
    secret: String,
    license_url: String,
}

fn packaged(metadata: Option<&str>, format: &str) -> bool {
    let Ok(data) = serde_json::from_str::<Value>(metadata.unwrap_or_default()) else {
        return false;
    };
    data["drm"]["protected"] == true
        && match format {
            "hls" => data["drm"]["manifest"] == "drm_master.m3u8",
            "dash" => data["drm"]["dash_manifest"] == "drm_manifest.mpd",
            _ => false,
        }
}

pub(super) fn required(explicit: bool, access: Option<&str>) -> bool {
    if explicit {
        return true;
    }
    let policy = std::env::var("MEDIA_DRM_POLICY").unwrap_or_else(|_| {
        if std::env::var("MEDIA_DRM_PROVIDER").is_ok_and(|v| !v.is_empty() && v != "none") {
            "paid_only".to_owned()
        } else {
            "explicit".to_owned()
        }
    });
    match policy.trim().to_ascii_lowercase().as_str() {
        "explicit" => false,
        "paid_only" => matches!(
            access.unwrap_or_default().trim().to_ascii_lowercase().as_str(),
            "paid" | "subscription" | "premium" | "pay-per-view" | "unlock"
        ),
        _ => true,
    }
}

impl LicenseConfig {
    pub(super) fn configured(metadata: Option<&str>, format: &str, provider: Option<&str>) -> Option<Self> {
        if provider.is_some_and(|p| p.eq_ignore_ascii_case("bunny")) || !packaged(metadata, format) {
            return None;
        }
        let provider = std::env::var("MEDIA_DRM_PROVIDER").ok()?.trim().to_ascii_lowercase();
        let certificate_url = match provider.as_str() {
            "widevine" | "playready" => None,
            "fairplay" if format == "hls" => {
                let cert = reqwest::Url::parse(&std::env::var("MEDIA_DRM_CERTIFICATE_URL").ok()?).ok()?;
                if cert.scheme() != "https"
                    || cert.host_str().is_none()
                    || !cert.username().is_empty()
                    || cert.password().is_some()
                    || cert.fragment().is_some()
                {
                    return None;
                }
                Some(cert.to_string())
            }
            _ => return None,
        };
        let secret = std::env::var("MEDIA_DRM_SECRET").ok()?;
        let url = reqwest::Url::parse(&std::env::var("DRM_PUBLIC_LICENSE_URL").ok()?).ok()?;
        if secret.trim().is_empty()
            || url.scheme() != "https"
            || url.host_str().is_none()
            || !url.username().is_empty()
            || url.password().is_some()
            || url.query().is_some()
            || url.fragment().is_some()
            || !url.path().ends_with("/api/v3/playback/drm-license")
        {
            return None;
        }
        Some(Self {
            provider,
            certificate_url,
            secret,
            license_url: url.to_string(),
        })
    }

    pub(super) fn issue(&self, user: i64, kind: &str, id: &str, session: &str) -> laravel::Result<Value> {
        let expiry = jiff::Timestamp::now()
            .checked_add(jiff::SignedDuration::from_secs(120))
            .map_err(|_| laravel::Error::msg("Invalid license expiration."))?;
        let claims = json!({"sub":user.to_string(), "content_type":kind, "content_id":id,
            "session_id":session, "provider":self.provider, "exp":expiry.as_second()});
        let encoded = URL_SAFE_NO_PAD.encode(claims.to_string().as_bytes());
        let mut mac = Hmac::<Sha256>::new_from_slice(self.secret.as_bytes())
            .map_err(|_| laravel::Error::msg("Invalid DRM configuration."))?;
        mac.update(encoded.as_bytes());
        let signature = URL_SAFE_NO_PAD.encode(mac.finalize().into_bytes());
        Ok(
            json!({"enabled":true, "provider":self.provider, "license_url":self.license_url,
            "certificate_url":self.certificate_url, "entitlement_token":format!("{encoded}.{signature}"),
            "expires_at":expiry.to_string(),
            "drm_systems":{"widevine":self.provider == "widevine",
                "fairplay":self.provider == "fairplay","playready":self.provider == "playready"}}),
        )
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn never_select_clear_or_missing_packages() {
        assert!(!packaged(None, "hls"));
        assert!(!packaged(
            Some(r#"{"drm":{"protected":true,"manifest":"master.m3u8"}}"#),
            "hls"
        ));
        assert!(packaged(
            Some(r#"{"drm":{"protected":true,"manifest":"drm_master.m3u8"}}"#),
            "hls"
        ));
        let dash = Some(r#"{"drm":{"protected":true,"dash_manifest":"drm_manifest.mpd"}}"#);
        assert!(packaged(dash, "dash"));
        assert!(!packaged(dash, "hls"));
        assert!(required(true, Some("free")));
    }

    #[test]
    fn broker_claims_are_bound_to_user_title_and_session() {
        let config = LicenseConfig {
            provider: "widevine".into(),
            certificate_url: None,
            secret: "fixture".into(),
            license_url: "https://example.org".into(),
        };
        let data = config.issue(17, "movie", "42", "session-1").unwrap();
        let (body, signature) = data["entitlement_token"].as_str().unwrap().split_once('.').unwrap();
        let mut mac = Hmac::<Sha256>::new_from_slice(b"fixture").unwrap();
        mac.update(body.as_bytes());
        mac.verify_slice(&URL_SAFE_NO_PAD.decode(signature).unwrap()).unwrap();
        let claims: Value = serde_json::from_slice(&URL_SAFE_NO_PAD.decode(body).unwrap()).unwrap();
        assert_eq!(claims["sub"], "17");
        assert_eq!(claims["content_id"], "42");
        assert_eq!(claims["session_id"], "session-1");
    }
}
