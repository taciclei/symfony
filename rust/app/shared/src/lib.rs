//! The parts of the PHP extension that do not need PHP. The files stay in
//! `rust/src`: this crate only gives them a public name.
#![allow(dead_code)] // The extension uses more of these files.

use std::borrow::Cow;

#[path = "../../../src/http_kernel/coercion.rs"]
mod coercion;
#[path = "../../../src/validator/text.rs"]
mod constraint;
#[path = "../../../src/routing/encoding.rs"]
mod encoding;
#[path = "../../../src/serializer/json/text.rs"]
mod json;
mod json_streamer;

/// The options that `JsonResponse` gives to `json_encode()`.
pub const JSON_HEX: i64 = 15;

/// Write a JSON string as `json_encode()` does.
#[inline]
pub fn write_json_string(output: &mut Vec<u8>, text: &str, options: i64) {
    // A `str` is valid UTF-8, which is the only failure of this function.
    json::Style(options).write(output, text.as_bytes());
}

/// `EmailValidator` in its HTML 5 mode.
pub fn is_email(text: &str) -> bool {
    if text.len() <= constraint::EMAIL {
        return constraint::email(text.as_bytes(), false);
    }
    // The extension leaves a longer text to PCRE. Read its parts one by one.
    let Some((local, domain)) = text.split_once('@') else {
        return false;
    };
    let valid =
        |local: &[u8], domain: &[u8]| constraint::email(&[local, b"@", domain].concat(), true);
    let mut labels = domain.split('.');
    !local.is_empty()
        && domain.contains('.')
        && local.as_bytes().chunks(500).all(|part| valid(part, b"a"))
        && labels.all(|label| label.len() <= 63 && valid(b"a", label.as_bytes()))
}

/// The code of the error that ends `UuidValidator`. In its strict mode, a text
/// without this error can still be too long or have a wrong version or variant.
pub fn uuid_error(text: &str, strict: bool) -> Option<&'static str> {
    let text = text.as_bytes();
    let text = if strict {
        text
    } else {
        constraint::loose_uuid(text)
    };
    constraint::uuid(text, strict)
}

/// Read a boolean as `FILTER_VALIDATE_BOOL` does.
pub fn boolean(text: &str) -> Option<bool> {
    coercion::flag(text.as_bytes())
}

/// Encode a generated path, which starts with a slash.
pub fn encode_path(path: &str) -> Option<Cow<'_, [u8]>> {
    encoding::path(path.as_bytes(), true, true)
}

/// Restore the characters that `UrlGenerator` keeps in an encoded query.
pub fn restore_query(query: &str) -> Option<Cow<'_, [u8]>> {
    encoding::query(query.as_bytes())
}

/// Whether a value adds a "." or ".." segment to the path between these texts.
pub fn adds_dots(prefix: &str, value: &str, rest: &str) -> bool {
    encoding::adds_dots(prefix.as_bytes(), value.as_bytes(), rest.as_bytes())
}
