// A template signature covers the original template and the representation
// identifiers in the MPD. The client can substitute only declared identifiers
// and decimal timing values, never a new path or file extension.
use base64::{Engine, engine::general_purpose::URL_SAFE_NO_PAD};
use regex::Regex;
use serde::{Deserialize, Serialize};
use std::sync::LazyLock;

static REPRESENTATION: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"<Representation\b[^>]*>").unwrap());
static ID: LazyLock<Regex> = LazyLock::new(|| Regex::new(r#"\sid\s*=\s*["']([a-zA-Z0-9_-]{1,64})["']"#).unwrap());
static RATE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r#"\sbandwidth\s*=\s*["']([0-9]{1,16})["']"#).unwrap());
static NUMBER: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^(Number|Time)(%0([1-9]|1[0-9]|20)d)?$").unwrap());

#[derive(Serialize, Deserialize)]
struct Pattern {
    file: String,
    ids: Vec<String>,
    rates: Vec<String>,
}

fn alternatives(values: &[String]) -> Option<String> {
    if values.is_empty() {
        return None;
    }
    Some(format!(
        "(?:{})",
        values.iter().map(|v| regex::escape(v)).collect::<Vec<_>>().join("|")
    ))
}

impl Pattern {
    fn matcher(&self) -> Option<Regex> {
        let parts: Vec<_> = self.file.split('$').collect();
        if parts.len() < 3 || parts.len() > 17 || parts.len() % 2 == 0 {
            return None;
        }
        let mut pattern = String::from("^");
        for (index, part) in parts.iter().enumerate() {
            if index % 2 == 0 {
                if !part.bytes().all(|c| c.is_ascii_alphanumeric() || b"-_./".contains(&c)) {
                    return None;
                }
                pattern.push_str(&regex::escape(part));
            } else {
                match *part {
                    "RepresentationID" => pattern.push_str(&alternatives(&self.ids)?),
                    "Bandwidth" => pattern.push_str(&alternatives(&self.rates)?),
                    token => {
                        let captures = NUMBER.captures(token)?;
                        let width = captures.get(3).map_or("1", |m| m.as_str());
                        pattern.push_str(&format!("[0-9]{{{width},20}}"));
                    }
                }
            }
        }
        pattern.push('$');
        Regex::new(&pattern).ok()
    }
}

pub(super) fn descriptor(xml: &str, file: &str) -> Option<String> {
    let mut pattern = Pattern {
        file: file.into(),
        ids: vec![],
        rates: vec![],
    };
    for tag in REPRESENTATION.find_iter(xml) {
        if file.contains("$RepresentationID$") {
            pattern.ids.push(ID.captures(tag.as_str())?[1].to_owned());
        }
        if file.contains("$Bandwidth$") {
            pattern.rates.push(RATE.captures(tag.as_str())?[1].to_owned());
        }
    }
    pattern.matcher()?;
    let encoded = URL_SAFE_NO_PAD.encode(serde_json::to_vec(&pattern).ok()?);
    (encoded.len() <= 4096).then_some(encoded)
}

// Call only after the HMAC over the descriptor has been verified.
pub(super) fn accepts(encoded: &str, file: &str) -> bool {
    let Some(bytes) = URL_SAFE_NO_PAD.decode(encoded).ok() else {
        return false;
    };
    let Ok(pattern) = serde_json::from_slice::<Pattern>(&bytes) else {
        return false;
    };
    pattern.matcher().is_some_and(|re| re.is_match(file))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn substitutions_stay_within_the_packaged_renditions() {
        let xml = r#"<Representation id="v1" bandwidth="500"/>"#;
        let d = descriptor(xml, "v/$RepresentationID$/part-$Number%05d$.m4s").unwrap();
        assert!(accepts(&d, "v/v1/part-00042.m4s"));
        assert!(!accepts(&d, "v/v2/part-00042.m4s"));
        assert!(!accepts(&d, "v/v1/part-42.m4s"));
        assert!(!accepts(&d, "v/v1/part-00042.mp4"));
        let d = descriptor(xml, "$Bandwidth$/seg-$Time$.m4s").unwrap();
        assert!(accepts(&d, "500/seg-123456.m4s"));
        assert!(!accepts(&d, "600/seg-123456.m4s"));
        assert!(descriptor(xml, "$Unknown$.mp4").is_none());
    }
}
