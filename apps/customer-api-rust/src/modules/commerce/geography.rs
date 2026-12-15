use std::net::{IpAddr, SocketAddr};

use laravel::axum::extract::ConnectInfo;
use laravel::db::{self, col};
use laravel::prelude::*;
#[derive(db::FromRow)]
struct CountryRecord {
    code: String,
}

pub(crate) async fn trusted_country(request: &Request) -> laravel::Result<Option<String>> {
    let environment = std::env::var("APP_ENV").unwrap_or_default();
    let development_country = std::env::var("PLAYBACK_GEO_DEVELOPMENT_COUNTRY").unwrap_or_else(|_| {
        if environment == "local" {
            "BD".to_owned()
        } else {
            String::new()
        }
    });
    if environment == "local" && valid_country(&development_country) {
        let country = development_country.to_ascii_uppercase();
        if country_is_enabled(&country).await? {
            return Ok(Some(country));
        }
    }

    let header_name = std::env::var("PLAYBACK_GEO_COUNTRY_HEADER").unwrap_or_else(|_| "CF-IPCountry".to_owned());
    if !valid_header_name(&header_name) {
        return Ok(None);
    }
    let peer_ip = request
        .extension::<ConnectInfo<SocketAddr>>()
        .map(|ConnectInfo(address)| address.ip());
    let trusted = peer_ip.is_some_and(|peer| {
        std::env::var("PLAYBACK_GEO_TRUSTED_PROXY_CIDRS")
            .unwrap_or_default()
            .split(',')
            .map(str::trim)
            .filter(|cidr| !cidr.is_empty())
            .any(|cidr| ip_in_cidr(peer, cidr))
    });
    if !trusted {
        return Ok(None);
    }
    let Some(country) = request
        .header(&header_name)
        .map(str::trim)
        .filter(|country| valid_country(country))
    else {
        return Ok(None);
    };
    let country = country.to_ascii_uppercase();
    if country_is_enabled(&country).await? {
        Ok(Some(country))
    } else {
        Ok(None)
    }
}

async fn country_is_enabled(code: &str) -> laravel::Result<bool> {
    let country: Option<CountryRecord> = db::table("countries")
        .select(["code"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("code").eq(code))
        .first()
        .await?;
    Ok(country.is_some_and(|country| country.code.eq_ignore_ascii_case(code)))
}

fn valid_country(code: &str) -> bool {
    let code = code.trim();
    code.len() == 2
        && code.bytes().all(|byte| byte.is_ascii_alphabetic())
        && !matches!(code.to_ascii_uppercase().as_str(), "XX" | "T1" | "A1")
}

fn valid_header_name(name: &str) -> bool {
    let mut bytes = name.bytes();
    bytes.next().is_some_and(|byte| byte.is_ascii_alphabetic())
        && name.len() <= 64
        && bytes.all(|byte| byte.is_ascii_alphanumeric() || byte == b'-')
}

fn ip_in_cidr(address: IpAddr, cidr: &str) -> bool {
    let Some((network, prefix)) = cidr.split_once('/') else {
        return address.to_string() == cidr;
    };
    let Ok(network) = network.parse::<IpAddr>() else {
        return false;
    };
    match (address, network) {
        (IpAddr::V4(address), IpAddr::V4(network)) => mask_matches(
            u128::from(u32::from(address)),
            u128::from(u32::from(network)),
            prefix,
            32,
        ),
        (IpAddr::V6(address), IpAddr::V6(network)) => {
            mask_matches(u128::from(address), u128::from(network), prefix, 128)
        }
        _ => false,
    }
}

fn mask_matches(address: u128, network: u128, prefix: &str, bits: u32) -> bool {
    let Ok(prefix) = prefix.parse::<u32>() else {
        return false;
    };
    if prefix > bits {
        return false;
    }
    if prefix == 0 {
        return true;
    }
    let shift = bits - prefix;
    (address >> shift) == (network >> shift)
}

#[cfg(test)]
mod tests {
    use super::{ip_in_cidr, valid_country, valid_header_name};
    use std::net::{IpAddr, Ipv4Addr, Ipv6Addr};

    #[test]
    fn country_codes_reject_reserved_and_malformed_values() {
        assert!(valid_country("bd"));
        assert!(!valid_country("XX"));
        assert!(!valid_country("T1"));
        assert!(!valid_country("USA"));
        assert!(!valid_country("1A"));
    }

    #[test]
    fn country_headers_follow_php_configuration_name_constraints() {
        assert!(valid_header_name("CF-IPCountry"));
        assert!(!valid_header_name("X_Forwarded_Country"));
        assert!(!valid_header_name("-invalid"));
        assert!(!valid_header_name(""));
    }

    #[test]
    fn trusted_proxy_cidr_matching_handles_ipv4_and_ipv6() {
        assert!(ip_in_cidr(IpAddr::V4(Ipv4Addr::new(10, 1, 2, 3)), "10.1.0.0/16"));
        assert!(!ip_in_cidr(IpAddr::V4(Ipv4Addr::new(10, 2, 2, 3)), "10.1.0.0/16"));
        assert!(ip_in_cidr(IpAddr::V6("2001:db8::1".parse().unwrap()), "2001:db8::/32"));
        assert!(!ip_in_cidr(IpAddr::V6(Ipv6Addr::LOCALHOST), "2001:db8::/32"));
        assert!(ip_in_cidr(IpAddr::V4(Ipv4Addr::LOCALHOST), "127.0.0.1"));
    }
}
