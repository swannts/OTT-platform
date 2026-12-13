use std::env;
use std::io;

use futures_util::TryStreamExt;
use laravel::axum::body::Body;
use laravel::axum::extract::{ConnectInfo, Request};
use laravel::axum::http::{HeaderMap, HeaderName, HeaderValue, StatusCode};
use laravel::axum::response::Response;
use reqwest::Client;

const DEFAULT_PHP_API_URL: &str = "http://api:8000/api";

/// Forward an unimplemented customer API path to PHP, which remains its policy authority.
pub async fn forward(request: Request) -> Response {
    if !is_customer_api_path(request.uri().path()) || !is_supported_method(request.method()) {
        return response(StatusCode::NOT_FOUND, "Not found");
    }

    let base_url = env::var("PHP_CUSTOMER_API_URL").unwrap_or_else(|_| DEFAULT_PHP_API_URL.to_owned());
    let Some(base_url) = base_url.trim_end_matches('/').strip_suffix("/api") else {
        return response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API upstream is not configured",
        );
    };

    let path = request
        .uri()
        .path()
        .trim_start_matches('/')
        .strip_prefix("api/")
        .unwrap_or(request.uri().path().trim_start_matches('/'));
    let mut upstream_url = format!("{base_url}/api/{path}");
    if let Some(query) = request.uri().query() {
        upstream_url.push('?');
        upstream_url.push_str(query);
    }

    let (parts, body) = request.into_parts();
    let mut headers = forward_request_headers(&parts.headers);
    if let Some(peer) = parts.extensions.get::<ConnectInfo<std::net::SocketAddr>>()
        && let Ok(value) = HeaderValue::from_str(&peer.0.ip().to_string())
    {
        headers.insert("x-forwarded-for", value);
    }
    let body = body
        .into_data_stream()
        .map_err(|error| io::Error::other(error.to_string()));

    let client = shared_client();

    let upstream = match client
        .request(parts.method, upstream_url)
        .headers(headers)
        .body(reqwest::Body::wrap_stream(body))
        .send()
        .await
    {
        Ok(upstream) => upstream,
        Err(_) => return response(StatusCode::BAD_GATEWAY, "Customer API upstream is unavailable"),
    };

    let status = upstream.status();
    let headers = forward_response_headers(upstream.headers());
    let body = Body::from_stream(upstream.bytes_stream());
    let mut result = Response::new(body);
    *result.status_mut() = status;
    *result.headers_mut() = headers;
    result
}

fn shared_client() -> &'static Client {
    static CLIENT: std::sync::OnceLock<Client> = std::sync::OnceLock::new();
    CLIENT.get_or_init(Client::new)
}

fn is_customer_api_path(path: &str) -> bool {
    let normalized = path.trim_start_matches('/');
    !normalized.is_empty()
        && !normalized
            .split('/')
            .any(|segment| matches!(segment, "admin" | "sanctum" | "debugbar" | "telescope" | "horizon"))
        && !normalized.starts_with("openapi")
        && !normalized.starts_with("docs")
}

fn is_supported_method(method: &laravel::axum::http::Method) -> bool {
    matches!(
        *method,
        laravel::axum::http::Method::GET
            | laravel::axum::http::Method::HEAD
            | laravel::axum::http::Method::POST
            | laravel::axum::http::Method::PUT
            | laravel::axum::http::Method::PATCH
            | laravel::axum::http::Method::DELETE
            | laravel::axum::http::Method::OPTIONS
    )
}

fn forward_request_headers(source: &HeaderMap) -> HeaderMap {
    let mut headers = HeaderMap::new();
    for (name, value) in source {
        if is_hop_by_hop(name) || matches!(name.as_str(), "host" | "forwarded" | "x-forwarded-for" | "x-real-ip") {
            continue;
        }
        headers.append(name.clone(), value.clone());
    }
    headers
}

fn forward_response_headers(source: &HeaderMap) -> HeaderMap {
    let mut headers = HeaderMap::new();
    for (name, value) in source {
        if !is_hop_by_hop(name) {
            headers.append(name.clone(), value.clone());
        }
    }
    headers
}

fn is_hop_by_hop(name: &HeaderName) -> bool {
    matches!(
        name.as_str(),
        "connection"
            | "keep-alive"
            | "proxy-authenticate"
            | "proxy-authorization"
            | "te"
            | "trailer"
            | "transfer-encoding"
            | "upgrade"
    )
}

fn response(status: StatusCode, message: &str) -> Response {
    let mut response = Response::new(Body::from(message.to_owned()));
    *response.status_mut() = status;
    response.headers_mut().insert(
        laravel::axum::http::header::CONTENT_TYPE,
        HeaderValue::from_static("text/plain; charset=utf-8"),
    );
    response
}

#[cfg(test)]
mod tests {
    use super::{forward_request_headers, forward_response_headers, is_customer_api_path, is_supported_method};
    use laravel::axum::http::{HeaderMap, HeaderName, HeaderValue};

    #[test]
    fn blocks_admin_and_framework_paths_from_fallback() {
        assert!(!is_customer_api_path("/admin/users"));
        assert!(!is_customer_api_path("/v3/admin/users"));
        assert!(!is_customer_api_path("/sanctum/csrf-cookie"));
        assert!(is_customer_api_path("/v3/playback/details"));
        assert!(is_customer_api_path("/login"));
    }

    #[test]
    fn remaining_customer_capability_routes_are_eligible_for_php_authoritative_proxy() {
        let customer_routes = [
            "/login",
            "/register",
            "/social-login",
            "/v3/profile-details",
            "/user-profile-list",
            "/save-userprofile",
            "/v3/watch-list",
            "/save-continuewatch",
            "/v3/playback/details",
            "/v3/playback/sessions/123/heartbeat",
            "/v3/subscription/process-payment",
            "/v3/user/billing-history",
            "/notification-list",
            "/v3/analytics/events/batch",
            "/initiate-session",
            "/save-download",
        ];

        for path in customer_routes {
            assert!(
                is_customer_api_path(path),
                "customer route should be forwarded to PHP: {path}"
            );
        }
    }

    #[test]
    fn allows_only_standard_customer_api_methods() {
        assert!(is_supported_method(&laravel::axum::http::Method::POST));
        assert!(!is_supported_method(&laravel::axum::http::Method::TRACE));
        assert!(!is_supported_method(&laravel::axum::http::Method::CONNECT));
    }

    #[test]
    fn forwards_authentication_locale_and_device_headers_but_drops_spoofable_proxy_headers() {
        let mut source = HeaderMap::new();
        source.insert("authorization", HeaderValue::from_static("Bearer token"));
        source.insert("cookie", HeaderValue::from_static("session=abc"));
        source.insert("app-locale", HeaderValue::from_static("bn"));
        source.insert("x-device-id", HeaderValue::from_static("device"));
        source.insert("x-forwarded-for", HeaderValue::from_static("127.0.0.1"));
        source.insert("host", HeaderValue::from_static("attacker.example"));
        source.insert("connection", HeaderValue::from_static("keep-alive"));

        let result = forward_request_headers(&source);
        assert_eq!(result["authorization"], "Bearer token");
        assert_eq!(result["cookie"], "session=abc");
        assert_eq!(result["app-locale"], "bn");
        assert_eq!(result["x-device-id"], "device");
        assert!(!result.contains_key("x-forwarded-for"));
        assert!(!result.contains_key("host"));
        assert!(!result.contains_key("connection"));
    }

    #[test]
    fn preserves_multiple_response_headers_and_cookies() {
        let mut source = HeaderMap::new();
        source.append("set-cookie", HeaderValue::from_static("a=1; Path=/"));
        source.append("set-cookie", HeaderValue::from_static("b=2; Path=/"));
        source.insert("content-type", HeaderValue::from_static("application/json"));
        source.insert(
            HeaderName::from_static("transfer-encoding"),
            HeaderValue::from_static("chunked"),
        );

        let result = forward_response_headers(&source);
        assert_eq!(result.get_all("set-cookie").iter().count(), 2);
        assert_eq!(result["content-type"], "application/json");
        assert!(!result.contains_key("transfer-encoding"));
    }
}
