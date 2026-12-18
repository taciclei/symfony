use super::super::headers::render;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

pub(super) fn redirect(code: i64) -> bool {
    matches!(code, 201 | 301 | 302 | 303 | 307 | 308)
}

// A hooked property can change between the two comparisons. Only invoke
// the second reader when the first comparison succeeds.
pub(super) fn matches(
    kind: &[u8],
    code: i64,
    again: impl FnOnce() -> PhpResult<i64>,
) -> PhpResult<Option<bool>> {
    let upper = match kind {
        b"isInvalid" => return Ok(Some(code < 100 || again()? >= 600)),
        b"isInformational" => 200,
        b"isSuccessful" => 300,
        b"isRedirection" => 400,
        b"isClientError" => 500,
        b"isServerError" => 600,
        b"isOk" => return Ok(Some(code == 200)),
        b"isForbidden" => return Ok(Some(code == 403)),
        b"isNotFound" => return Ok(Some(code == 404)),
        b"isEmpty" => return Ok(Some(matches!(code, 204 | 304))),
        _ => return Ok(None),
    };
    Ok(Some(code >= upper - 100 && again()? < upper))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_test(code: i64, operation: &ZendStr) -> i32 {
    let kind = operation.as_bytes();
    if kind == b"isRedirect" {
        return i32::from(redirect(code));
    }
    match matches(kind, code, || Ok(code)) {
        Ok(Some(value)) => i32::from(value),
        _ => -1,
    }
}

macro_rules! status_reader {
    ($name:ident, $kind:literal) => {
        #[unsafe(no_mangle)]
        extern "C" fn $name(code: i64) -> bool {
            matches!(matches($kind, code, || Ok(code)), Ok(Some(true)))
        }
    };
}

status_reader!(symfony_status_client_error, b"isClientError");
status_reader!(symfony_status_empty, b"isEmpty");
status_reader!(symfony_status_forbidden, b"isForbidden");
status_reader!(symfony_status_informational, b"isInformational");
status_reader!(symfony_status_invalid, b"isInvalid");
status_reader!(symfony_status_not_found, b"isNotFound");
status_reader!(symfony_status_ok, b"isOk");
status_reader!(symfony_status_redirection, b"isRedirection");
status_reader!(symfony_status_server_error, b"isServerError");
status_reader!(symfony_status_successful, b"isSuccessful");

#[unsafe(no_mangle)]
extern "C" fn symfony_status_redirect(code: i64) -> bool {
    redirect(code)
}

// Read the current public status table on every call. The original setter
// handles invalid codes, missing text, references and observable coercions.
#[unsafe(no_mangle)]
extern "C" fn symfony_response_reason(
    status: i64,
    text: &Zval,
    table: &ZendHashTable,
) -> *const Zval {
    if !(100..600).contains(&status) {
        return std::ptr::null();
    }
    let reason = if text.is_null() {
        table.get_index(status)
    } else {
        Some(text)
    };
    reason
        .filter(|v| v.is_string())
        .map_or(std::ptr::null(), std::ptr::from_ref)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_response_render(
    version: &ZendStr,
    status: i64,
    text: &ZendStr,
    headers: &ZendHashTable,
    cookies: &ZendHashTable,
    content: &ZendStr,
    result: &mut MaybeUninit<Zval>,
) {
    let length = version.as_bytes().len() + text.as_bytes().len() + content.as_bytes().len();
    if !(100..600).contains(&status) || length > 1024 * 1024 {
        return;
    }
    let mut out = Vec::with_capacity(length + 256);
    out.extend_from_slice(b"HTTP/");
    out.extend_from_slice(version.as_bytes());
    out.extend_from_slice(b" ");
    let status = status as u16;
    out.extend_from_slice(&[
        b'0' + (status / 100) as u8,
        b'0' + (status / 10 % 10) as u8,
        b'0' + (status % 10) as u8,
        b' ',
    ]);
    out.extend_from_slice(text.as_bytes());
    out.extend_from_slice(b"\r\n");
    if render::with_cookies(&mut out, headers, Some(cookies)).is_none() {
        return;
    }
    out.extend_from_slice(b"\r\n");
    out.extend_from_slice(content.as_bytes());
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(&out, false));
    result.write(value);
}

// False asks for the original date calculation. The PHP cast preserves
// leading signs, overflow and the exact behavior of numeric prefixes.
#[unsafe(no_mangle)]
extern "C" fn symfony_response_max_age(
    headers: &ZendHashTable,
    cache: &ZendHashTable,
    result: &mut MaybeUninit<Zval>,
) {
    match cache.get("s-maxage").or_else(|| cache.get("max-age")) {
        Some(value) if value.is_string() || value.is_true() => {
            result.write(value.shallow_clone());
        }
        None if headers.get("expires").is_none() => {
            result.write(Zval::null());
        }
        _ => {}
    }
}

fn content_type(headers: &ZendHashTable) -> Option<&[u8]> {
    let line = headers.get("content-type")?.array()?.get_index(0)?;
    Some(line.zend_str()?.as_bytes())
}

#[unsafe(no_mangle)]
extern "C" fn symfony_json_type(headers: &ZendHashTable) -> i32 {
    if headers.get("content-type").is_none() {
        return 1;
    }
    content_type(headers).map_or(-1, |value| i32::from(value == b"text/javascript"))
}

fn ordinary_response(headers: &ZendHashTable, server: &ZendHashTable, status: i64) -> bool {
    (200..600).contains(&status)
        && !matches!(status, 204 | 304)
        && headers.get("transfer-encoding").is_none()
        && headers.get("content-disposition").is_none()
        && server
            .get("SERVER_PROTOCOL")
            .is_none_or(|p| p.zend_str().is_some_and(|v| v.as_bytes() != b"HTTP/1.0"))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_default_media_type(
    headers: &ZendHashTable,
    server: &ZendHashTable,
    status: i64,
    charset: &Zval,
    result: &mut MaybeUninit<Zval>,
) {
    if headers.get("content-type").is_some() || !ordinary_response(headers, server, status) {
        return;
    }
    let charset = if charset.is_null() {
        b"utf-8".as_slice()
    } else if charset.is_string() {
        match charset.zend_str().map(ZendStr::as_bytes) {
            Some(b"0" | b"") => b"utf-8",
            Some(bytes) if bytes.len() <= 1024 => bytes,
            _ => return,
        }
    } else {
        return;
    };
    let mut field = Vec::with_capacity(19 + charset.len());
    field.extend_from_slice(b"text/html; charset=");
    field.extend_from_slice(charset);
    result.write(super::policy::text(&field));
}

// A response requiring any field mutation, a protocol comparison with a
// non-string or legacy attachment handling must use the ordered path.
#[unsafe(no_mangle)]
extern "C" fn symfony_prepared_headers(
    headers: &ZendHashTable,
    server: &ZendHashTable,
    status: i64,
) -> bool {
    if !ordinary_response(headers, server, status) {
        return false;
    }
    let Some(value) = content_type(headers) else {
        return false;
    };
    !value
        .get(..5)
        .is_some_and(|s| s.eq_ignore_ascii_case(b"text/"))
        || value.windows(7).any(|s| s.eq_ignore_ascii_case(b"charset"))
}
