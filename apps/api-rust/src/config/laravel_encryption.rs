use aes::Aes256;
use aes::cipher::{BlockModeDecrypt, KeyIvInit, block_padding::Pkcs7};
use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use hmac::{Hmac, Mac};
use serde::Deserialize;
use sha2::Sha256;

type Aes256CbcDecryptor = cbc::Decryptor<Aes256>;
type HmacSha256 = Hmac<Sha256>;

#[derive(Deserialize)]
struct LaravelPayload {
    iv: String,
    value: String,
    mac: String,
}

/// Decrypt a Laravel `Crypt::encryptString` value using the configured AES-256-CBC key.
///
/// The MAC is verified before ciphertext decryption. This intentionally fails closed for
/// unsupported ciphers, malformed payloads, and incorrect keys.
pub(crate) fn decrypt_string(encrypted: &str, app_key: &str) -> Result<String, &'static str> {
    let key = parse_key(app_key)?;
    let encoded_payload = STANDARD
        .decode(encrypted)
        .map_err(|_| "The encrypted integration value is malformed.")?;
    let payload: LaravelPayload =
        serde_json::from_slice(&encoded_payload).map_err(|_| "The encrypted integration value is malformed.")?;

    let mut mac =
        <HmacSha256 as hmac::digest::KeyInit>::new_from_slice(&key).map_err(|_| "The encryption key is invalid.")?;
    mac.update(payload.iv.as_bytes());
    mac.update(payload.value.as_bytes());
    let provided_mac = hex::decode(payload.mac).map_err(|_| "The encrypted integration value is malformed.")?;
    mac.verify_slice(&provided_mac)
        .map_err(|_| "The encrypted integration value failed authentication.")?;

    let iv = STANDARD
        .decode(payload.iv)
        .map_err(|_| "The encrypted integration value is malformed.")?;
    let mut ciphertext = STANDARD
        .decode(payload.value)
        .map_err(|_| "The encrypted integration value is malformed.")?;
    if iv.len() != 16 || ciphertext.is_empty() || ciphertext.len() % 16 != 0 {
        return Err("The encrypted integration value is malformed.");
    }

    let plaintext = Aes256CbcDecryptor::new_from_slices(&key, &iv)
        .map_err(|_| "The encryption key is invalid.")?
        .decrypt_padded::<Pkcs7>(&mut ciphertext)
        .map_err(|_| "The encrypted integration value could not be decrypted.")?;
    String::from_utf8(plaintext.to_vec()).map_err(|_| "The encrypted integration value is not valid text.")
}

fn parse_key(app_key: &str) -> Result<Vec<u8>, &'static str> {
    let key = app_key
        .strip_prefix("base64:")
        .map(|encoded| STANDARD.decode(encoded))
        .unwrap_or_else(|| Ok(app_key.as_bytes().to_vec()))
        .map_err(|_| "The encryption key is invalid.")?;
    if key.len() != 32 {
        return Err("Laravel AES-256-CBC requires a 32-byte APP_KEY.");
    }
    Ok(key)
}

#[cfg(test)]
mod tests {
    use aes::Aes256;
    use aes::cipher::{BlockModeEncrypt, KeyIvInit, block_padding::Pkcs7};
    use base64::Engine;
    use base64::engine::general_purpose::STANDARD;
    use hmac::{Hmac, Mac};
    use serde_json::json;
    use sha2::Sha256;

    use super::decrypt_string;

    type Aes256CbcEncryptor = cbc::Encryptor<Aes256>;
    type HmacSha256 = Hmac<Sha256>;

    fn laravel_encrypt(value: &str, key: &[u8], iv: &[u8]) -> String {
        let mut ciphertext = vec![0; value.len() + 16];
        ciphertext[..value.len()].copy_from_slice(value.as_bytes());
        let ciphertext = Aes256CbcEncryptor::new_from_slices(key, iv)
            .unwrap()
            .encrypt_padded::<Pkcs7>(&mut ciphertext, value.len())
            .unwrap()
            .to_vec();
        let iv = STANDARD.encode(iv);
        let value = STANDARD.encode(ciphertext);
        let mut mac = <HmacSha256 as hmac::digest::KeyInit>::new_from_slice(key).unwrap();
        mac.update(iv.as_bytes());
        mac.update(value.as_bytes());
        let payload = json!({"iv": iv, "value": value, "mac": hex::encode(mac.finalize().into_bytes()), "tag": ""});
        STANDARD.encode(payload.to_string())
    }

    #[test]
    fn decrypts_laravel_aes_256_cbc_payloads() {
        let key = [7_u8; 32];
        let iv = [3_u8; 16];
        let encrypted = laravel_encrypt("provider-secret", &key, &iv);
        let app_key = format!("base64:{}", STANDARD.encode(key));
        assert_eq!(decrypt_string(&encrypted, &app_key).unwrap(), "provider-secret");
    }

    #[test]
    fn rejects_modified_payloads_before_decryption() {
        let key = [7_u8; 32];
        let iv = [3_u8; 16];
        let mut payload: serde_json::Value =
            serde_json::from_slice(&STANDARD.decode(laravel_encrypt("provider-secret", &key, &iv)).unwrap()).unwrap();
        payload["value"] = json!(STANDARD.encode("tampered"));
        let encrypted = STANDARD.encode(payload.to_string());
        let app_key = format!("base64:{}", STANDARD.encode(key));
        assert_eq!(
            decrypt_string(&encrypted, &app_key).unwrap_err(),
            "The encrypted integration value failed authentication."
        );
    }

    #[test]
    fn rejects_wrong_key_sizes_and_unrecognized_payloads() {
        assert!(decrypt_string("not-base64", "short").is_err());
        assert!(decrypt_string("e30=", &format!("base64:{}", STANDARD.encode([1_u8; 32]))).is_err());
    }
}
