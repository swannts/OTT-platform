use std::collections::HashMap;
use std::fs;
use std::io::Cursor;
use std::path::{Path, PathBuf};
use std::sync::{Mutex, OnceLock};
use std::time::UNIX_EPOCH;

use image::GenericImageView;
use laravel::axum::http::{HeaderValue, header};
use laravel::http::{IntoResponse, Response, StatusCode};
use laravel::prelude::*;
use serde_json::json;

const MAX_FILE_BYTES: u64 = 30 * 1024 * 1024;
const MAX_IMAGE_DIMENSION: u32 = 16_384;
const MAX_DECODE_BYTES: u64 = 64 * 1024 * 1024;
const HASH_WIDTH: u32 = 32;
const HASH_COMPONENTS_X: u32 = 4;
const HASH_COMPONENTS_Y: u32 = 3;

#[laravel::query]
pub struct BlurhashQuery {
    url: Option<String>,
}

#[derive(Debug)]
enum BlurhashError {
    NotFound(&'static str),
    InvalidImage,
}

pub async fn show(Query(query): Query<BlurhashQuery>) -> Response {
    let Some(url) = query.url else {
        return error_response(StatusCode::NOT_FOUND, "Only public storage images are supported.");
    };
    if url.len() > 4_096 {
        return error_response(StatusCode::NOT_FOUND, "Only public storage images are supported.");
    }
    let Some(path) = public_storage_path(&url) else {
        return error_response(StatusCode::NOT_FOUND, "Only public storage images are supported.");
    };

    match tokio::task::spawn_blocking(move || create_blurhash(&path)).await {
        Ok(Ok(hash)) => {
            let mut response = Json(json!({ "blur_hash": hash })).into_response();
            response.headers_mut().insert(
                header::CACHE_CONTROL,
                HeaderValue::from_static("public, max-age=31536000"),
            );
            response
        }
        Ok(Err(BlurhashError::NotFound(message))) => error_response(StatusCode::NOT_FOUND, message),
        Ok(Err(BlurhashError::InvalidImage)) => {
            error_response(StatusCode::UNPROCESSABLE_ENTITY, "Could not create image placeholder.")
        }
        Err(_) => error_response(StatusCode::UNPROCESSABLE_ENTITY, "Could not create image placeholder."),
    }
}

fn public_storage_path(url: &str) -> Option<PathBuf> {
    let url_path = path_from_url(url)?;
    let encoded_relative = url_path.strip_prefix("/storage/")?;
    if encoded_relative.is_empty() {
        return None;
    }

    let relative = percent_decode(encoded_relative)?;
    if relative.contains('\0') || relative.split('/').any(|segment| matches!(segment, "." | "..")) {
        return None;
    }

    let root = std::env::var_os("PUBLIC_STORAGE_PATH")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("storage/app/public"));
    Some(root.join(relative))
}

fn path_from_url(url: &str) -> Option<&str> {
    let value = url.split(['?', '#']).next()?;
    let path_start = if let Some((scheme, authority)) = value.split_once("://") {
        authority.find('/').map(|index| index + scheme.len() + 3)?
    } else if let Some(authority) = value.strip_prefix("//") {
        authority.find('/').map(|index| index + 2)?
    } else {
        0
    };
    Some(&value[path_start..])
}

fn percent_decode(value: &str) -> Option<String> {
    let bytes = value.as_bytes();
    let mut decoded = Vec::with_capacity(bytes.len());
    let mut index = 0;
    while index < bytes.len() {
        if bytes[index] == b'%'
            && index + 2 < bytes.len()
            && let (Some(high), Some(low)) = (hex(bytes[index + 1]), hex(bytes[index + 2]))
        {
            decoded.push((high << 4) | low);
            index += 3;
            continue;
        }
        decoded.push(bytes[index]);
        index += 1;
    }
    String::from_utf8(decoded).ok()
}

fn hex(value: u8) -> Option<u8> {
    match value {
        b'0'..=b'9' => Some(value - b'0'),
        b'a'..=b'f' => Some(value - b'a' + 10),
        b'A'..=b'F' => Some(value - b'A' + 10),
        _ => None,
    }
}

fn create_blurhash(path: &Path) -> Result<String, BlurhashError> {
    let root = std::env::var_os("PUBLIC_STORAGE_PATH")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("storage/app/public"));
    create_blurhash_under_root(path, &root)
}

fn create_blurhash_under_root(path: &Path, root: &Path) -> Result<String, BlurhashError> {
    let canonical_root = fs::canonicalize(root).map_err(|_| BlurhashError::NotFound("Image not found."))?;
    let canonical_path = fs::canonicalize(path).map_err(|_| BlurhashError::NotFound("Image not found."))?;
    if !canonical_path.starts_with(&canonical_root) {
        return Err(BlurhashError::NotFound("Invalid image path."));
    }

    let metadata = fs::metadata(&canonical_path).map_err(|_| BlurhashError::NotFound("Image not found."))?;
    if !metadata.is_file() || metadata.len() > MAX_FILE_BYTES {
        return Err(BlurhashError::NotFound("Image not found."));
    }
    let modified = metadata
        .modified()
        .ok()
        .and_then(|time| time.duration_since(UNIX_EPOCH).ok())
        .map_or(0, |duration| duration.as_nanos());
    let cache_key = format!("{}:{modified}:{}", canonical_path.display(), metadata.len());
    if let Some(hash) = cache()
        .lock()
        .unwrap_or_else(std::sync::PoisonError::into_inner)
        .get(&cache_key)
        .cloned()
    {
        return Ok(hash);
    }

    let bytes = fs::read(&canonical_path).map_err(|_| BlurhashError::NotFound("Image not found."))?;
    if bytes.len() as u64 > MAX_FILE_BYTES {
        return Err(BlurhashError::NotFound("Image not found."));
    }
    let mut reader = image::ImageReader::new(Cursor::new(bytes))
        .with_guessed_format()
        .map_err(|_| BlurhashError::InvalidImage)?;
    let mut limits = image::Limits::default();
    limits.max_image_width = Some(MAX_IMAGE_DIMENSION);
    limits.max_image_height = Some(MAX_IMAGE_DIMENSION);
    limits.max_alloc = Some(MAX_DECODE_BYTES);
    reader.limits(limits);
    let source = reader.decode().map_err(|_| BlurhashError::InvalidImage)?;
    let (source_width, source_height) = source.dimensions();
    if source_width == 0 || source_height == 0 {
        return Err(BlurhashError::InvalidImage);
    }

    let scale = (HASH_WIDTH as f64 / f64::from(source_width.max(source_height))).min(1.0);
    let width = (f64::from(source_width) * scale).round().max(1.0) as u32;
    let height = (f64::from(source_height) * scale).round().max(1.0) as u32;
    let source_pixels = source.to_rgba8().into_raw();
    let thumbnail = gd_resample_rgba(source_width, source_height, &source_pixels, width, height);
    let hash = encode_php_compatible_blurhash(width, height, &thumbnail);

    let mut cached = cache().lock().unwrap_or_else(std::sync::PoisonError::into_inner);
    if cached.len() >= 1_024 {
        cached.clear();
    }
    cached.insert(cache_key, hash.clone());
    Ok(hash)
}

fn encode_php_compatible_blurhash(width: u32, height: u32, pixels: &[u8]) -> String {
    const BASE83: &[u8] = b"0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz#$%*+,-.:;=?@[]^_{|}~";

    let mut components = Vec::with_capacity((HASH_COMPONENTS_X * HASH_COMPONENTS_Y) as usize);
    for component_y in 0..HASH_COMPONENTS_Y {
        for component_x in 0..HASH_COMPONENTS_X {
            let normalization = if component_x == 0 && component_y == 0 { 1.0 } else { 2.0 };
            let mut factor = [0.0_f64; 3];
            for x in 0..width {
                for y in 0..height {
                    let basis = (std::f64::consts::PI * f64::from(x) * f64::from(component_x) / f64::from(width)).cos()
                        * (std::f64::consts::PI * f64::from(y) * f64::from(component_y) / f64::from(height)).cos();
                    let offset = ((y * width + x) * 4) as usize;
                    for channel in 0..3 {
                        factor[channel] += basis * srgb_to_linear(f64::from(pixels[offset + channel]));
                    }
                }
            }
            let scale = normalization / f64::from(width * height);
            components.push([factor[0] * scale, factor[1] * scale, factor[2] * scale]);
        }
    }

    let mut hash = String::with_capacity(4 + 2 * components.len());
    push_base83(
        &mut hash,
        HASH_COMPONENTS_X - 1 + (HASH_COMPONENTS_Y - 1) * 9,
        1,
        BASE83,
    );

    let dc = components[0];
    let dc = (linear_to_srgb(dc[0]) << 16) | (linear_to_srgb(dc[1]) << 8) | linear_to_srgb(dc[2]);
    let ac = &components[1..];
    let maximum = ac
        .iter()
        .flat_map(|component| component.iter())
        .copied()
        .fold(0.0_f64, f64::max);
    let quantized_maximum = (maximum * 166.0 - 0.5).floor().clamp(0.0, 82.0) as u32;
    let maximum_value = f64::from(quantized_maximum + 1) / 166.0;

    push_base83(&mut hash, quantized_maximum, 1, BASE83);
    push_base83(&mut hash, dc, 4, BASE83);
    for component in ac {
        let red = quantize_ac(component[0] / maximum_value);
        let green = quantize_ac(component[1] / maximum_value);
        let blue = quantize_ac(component[2] / maximum_value);
        push_base83(&mut hash, red * 19 * 19 + green * 19 + blue, 2, BASE83);
    }
    hash
}

// Mirrors GD's imagecopyresampled area weighting used by the PHP endpoint.
fn gd_resample_rgba(src_width: u32, src_height: u32, source: &[u8], dst_width: u32, dst_height: u32) -> Vec<u8> {
    let mut destination = vec![0_u8; (dst_width * dst_height * 4) as usize];
    for dst_y in 0..dst_height {
        let sy1 = dst_y as f32 * src_height as f32 / dst_height as f32;
        let sy2 = (dst_y + 1) as f32 * src_height as f32 / dst_height as f32;
        for dst_x in 0..dst_width {
            let sx1 = dst_x as f32 * src_width as f32 / dst_width as f32;
            let sx2 = (dst_x + 1) as f32 * src_width as f32 / dst_width as f32;
            let mut red = 0.0_f32;
            let mut green = 0.0_f32;
            let mut blue = 0.0_f32;
            let mut alpha = 0.0_f32;
            let mut alpha_sum = 0.0_f32;
            let mut contribution_sum = 0.0_f32;
            let mut samples = 0.0_f32;

            let mut sy = sy1;
            while sy < sy2 {
                let y_floor = sy.floor();
                let y_portion = if y_floor == sy1.floor() {
                    (1.0 - (sy - y_floor)).min(sy2 - sy1)
                } else if sy == sy2.floor() {
                    sy2 - sy2.floor()
                } else {
                    1.0
                };
                sy = y_floor;

                let mut sx = sx1;
                while sx < sx2 {
                    let x_floor = sx.floor();
                    let x_portion = if x_floor == sx1.floor() {
                        (1.0 - (sx - x_floor)).min(sx2 - sx1)
                    } else if sx == sx2.floor() {
                        sx2 - sx2.floor()
                    } else {
                        1.0
                    };
                    let contribution = x_portion * y_portion;
                    let pixel_offset = ((sy as u32 * src_width + sx as u32) * 4) as usize;
                    let source_alpha = 127.0 - (f32::from(source[pixel_offset + 3]) / 2.0).floor();
                    let alpha_factor = (127.0 - source_alpha) * contribution;
                    red += f32::from(source[pixel_offset]) * alpha_factor;
                    green += f32::from(source[pixel_offset + 1]) * alpha_factor;
                    blue += f32::from(source[pixel_offset + 2]) * alpha_factor;
                    alpha += source_alpha * contribution;
                    alpha_sum += alpha_factor;
                    contribution_sum += contribution;
                    samples += contribution;
                    sx += 1.0;
                }
                sy += 1.0;
            }

            if samples != 0.0 {
                red /= samples;
                green /= samples;
                blue /= samples;
                alpha /= samples;
            }
            if alpha_sum != 0.0 {
                if contribution_sum != 0.0 {
                    alpha_sum /= contribution_sum;
                }
                red /= alpha_sum;
                green /= alpha_sum;
                blue /= alpha_sum;
            }
            let offset = ((dst_y * dst_width + dst_x) * 4) as usize;
            // imagecreatetruecolor() enables alpha blending by default and starts
            // with opaque black pixels, so GD composites the resized result over black.
            let opacity = 127 - gd_round_channel(alpha).min(127) as u32;
            destination[offset] = composite_over_black(gd_round_channel(red), opacity);
            destination[offset + 1] = composite_over_black(gd_round_channel(green), opacity);
            destination[offset + 2] = composite_over_black(gd_round_channel(blue), opacity);
            destination[offset + 3] = 255;
        }
    }
    destination
}

fn gd_round_channel(value: f32) -> u8 {
    if value >= 255.5 { 255 } else { (value + 0.5) as u8 }
}

fn composite_over_black(channel: u8, opacity: u32) -> u8 {
    (u32::from(channel) * opacity / 127) as u8
}

fn srgb_to_linear(value: f64) -> f64 {
    let value = value / 255.0;
    if value <= 0.04045 {
        value / 12.92
    } else {
        ((value + 0.055) / 1.055).powf(2.4)
    }
}

fn linear_to_srgb(value: f64) -> u32 {
    let normalized = value.clamp(0.0, 1.0);
    let rounded = if normalized <= 0.0031308 {
        (normalized * 12.92 * 255.0 + 0.5).round()
    } else {
        ((1.055 * normalized.powf(1.0 / 2.4) - 0.055) * 255.0 + 0.5).round()
    };
    rounded.clamp(0.0, 255.0) as u32
}

fn quantize_ac(value: f64) -> u32 {
    let sign = if value < 0.0 {
        -1.0
    } else if value > 0.0 {
        1.0
    } else {
        0.0
    };
    (sign * value.abs().sqrt() * 9.0 + 9.5).floor().clamp(0.0, 18.0) as u32
}

fn push_base83(output: &mut String, mut value: u32, length: u32, alphabet: &[u8]) {
    let mut digits = vec![0; length as usize];
    for index in (0..length as usize).rev() {
        digits[index] = (value % 83) as usize;
        value /= 83;
    }
    for digit in digits {
        output.push(alphabet[digit] as char);
    }
}

fn cache() -> &'static Mutex<HashMap<String, String>> {
    static CACHE: OnceLock<Mutex<HashMap<String, String>>> = OnceLock::new();
    CACHE.get_or_init(|| Mutex::new(HashMap::new()))
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "message": message }))).into_response()
}

#[cfg(test)]
mod tests {
    use std::fs;
    use std::path::Path;
    use std::time::{SystemTime, UNIX_EPOCH};

    use super::{BlurhashError, create_blurhash_under_root, path_from_url, percent_decode, public_storage_path};

    #[test]
    fn extracts_storage_paths_from_absolute_and_relative_urls() {
        assert_eq!(
            path_from_url("https://cdn.example/storage/posters/movie.jpg?size=small"),
            Some("/storage/posters/movie.jpg")
        );
        assert_eq!(
            path_from_url("/storage/posters/movie.jpg"),
            Some("/storage/posters/movie.jpg")
        );
        assert_eq!(path_from_url("https://cdn.example/no-image.jpg"), Some("/no-image.jpg"));
    }

    #[test]
    fn decodes_percent_escapes_and_rejects_invalid_utf8() {
        assert_eq!(
            percent_decode("posters/My%20Movie.jpg").as_deref(),
            Some("posters/My Movie.jpg")
        );
        assert_eq!(percent_decode("%FF"), None);
    }

    #[test]
    fn only_accepts_safe_public_storage_paths() {
        assert!(public_storage_path("https://cdn.example/storage/posters/movie.jpg").is_some());
        assert!(public_storage_path("https://cdn.example/external/movie.jpg").is_none());
        assert!(public_storage_path("https://cdn.example/storage/%2e%2e/private/file.jpg").is_none());
        assert!(public_storage_path("https://cdn.example/storage/%00file.jpg").is_none());
    }

    #[test]
    fn generates_and_caches_a_hash_for_an_image_under_the_storage_root() {
        let nonce = SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_nanos();
        let root = std::env::temp_dir().join(format!("ott-blurhash-{}-{nonce}", std::process::id()));
        fs::create_dir_all(&root).unwrap();
        let image_path = root.join("sample.png");
        image::RgbaImage::from_pixel(8, 4, image::Rgba([32, 96, 160, 255]))
            .save(&image_path)
            .unwrap();

        let hash = create_blurhash_under_root(&image_path, &root).unwrap();
        assert_eq!(hash.len(), 28);
        assert_eq!(create_blurhash_under_root(&image_path, &root).unwrap(), hash);

        fs::remove_dir_all(root).unwrap();
    }

    #[test]
    fn rejects_symlinks_that_escape_the_public_storage_root() {
        let nonce = SystemTime::now().duration_since(UNIX_EPOCH).unwrap().as_nanos();
        let root = std::env::temp_dir().join(format!("ott-blurhash-root-{}-{nonce}", std::process::id()));
        let outside = std::env::temp_dir().join(format!("ott-blurhash-outside-{}-{nonce}.png", std::process::id()));
        fs::create_dir_all(&root).unwrap();
        image::RgbaImage::from_pixel(2, 2, image::Rgba([255, 0, 0, 255]))
            .save(&outside)
            .unwrap();
        let linked = root.join("linked.png");
        #[cfg(unix)]
        std::os::unix::fs::symlink(&outside, &linked).unwrap();

        #[cfg(unix)]
        assert!(matches!(
            create_blurhash_under_root(Path::new(&linked), &root),
            Err(BlurhashError::NotFound("Invalid image path."))
        ));

        fs::remove_dir_all(root).unwrap();
        fs::remove_file(outside).unwrap();
    }
}
