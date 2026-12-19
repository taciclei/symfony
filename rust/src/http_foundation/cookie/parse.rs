use super::super::headers::{builtin, cb, put, text};
use super::{binary, bytes};
use crate::registry::{array, copy};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn php_trim(value: &[u8]) -> &[u8] {
    let accepted = |byte: &u8| b" \t\n\r\0\x0b".contains(byte);
    let start = value
        .iter()
        .position(|byte| !accepted(byte))
        .unwrap_or(value.len());
    let end = value
        .iter()
        .rposition(|byte| !accepted(byte))
        .map_or(start, |index| index + 1);
    &value[start..end]
}
fn field(data: &Zval, name: &str) -> PhpResult<Zval> {
    Ok(copy(array(data)?.get(name).ok_or_else(|| {
        PhpException::from("Missing cookie field.")
    })?))
}

#[php_function]
pub fn symfony_rust_cookie_parse(
    cookie: &Zval,
    decode: bool,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut data = Zval::new_array();
    for (name, value) in [
        ("expires", 0_i64.into_zval(false)?),
        ("path", text("/")?),
        ("domain", Zval::null()),
        ("secure", Zval::null()),
        ("httponly", false.into_zval(false)?),
        ("raw", (!decode).into_zval(false)?),
        ("samesite", Zval::null()),
        ("partitioned", false.into_zval(false)?),
    ] {
        put(&mut data, &text(name)?, &value)?;
    }
    let mut segments = bytes(cookie)?.splitn(2, |byte| *byte == b';');
    let pair = segments.next().unwrap_or_default();
    let attributes = segments.next().unwrap_or_default();
    let mut pair = pair.splitn(2, |byte| *byte == b'=');
    let mut name = binary(php_trim(pair.next().unwrap_or_default()).to_vec());
    let mut value = pair
        .next()
        .map(|value| binary(php_trim(value).to_vec()))
        .unwrap_or_else(Zval::null);
    if decode {
        name = cb(calls, "decode", vec![&name])?;
        if !value.dereference().is_null() {
            value = cb(calls, "decode", vec![&value])?;
        }
    }
    for attribute in attributes.split(|byte| *byte == b';') {
        let mut parts = attribute.splitn(2, |byte| *byte == b'=');
        let attribute_name = php_trim(parts.next().unwrap_or_default()).to_ascii_lowercase();
        let key = match attribute_name.as_slice() {
            b"expires" => "expires",
            b"path" => "path",
            b"domain" => "domain",
            b"secure" => "secure",
            b"httponly" => "httponly",
            b"samesite" => "samesite",
            b"partitioned" => "partitioned",
            b"max-age" => "max-age",
            _ => continue,
        };
        let mut attribute_value = binary(php_trim(parts.next().unwrap_or_default()).to_vec());
        match key {
            "secure" | "httponly" | "partitioned" => attribute_value = true.into_zval(false)?,
            "expires" => {
                attribute_value = binary(
                    bytes(&attribute_value)?
                        .iter()
                        .copied()
                        .filter(|byte| *byte != b'"')
                        .collect(),
                );
                if cb(calls, "numeric", vec![&attribute_value])?.coerce_to_bool() {
                    attribute_value = cb(calls, "expires", vec![&attribute_value])?;
                } else {
                    attribute_value = cb(calls, "date", vec![&attribute_value])?;
                    if attribute_value.dereference().is_false() {
                        continue;
                    }
                    attribute_value = if let Some(value) = attribute_value.dereference().long() {
                        value.max(1).into_zval(false)?
                    } else {
                        cb(calls, "date_floor", vec![&attribute_value])?
                    };
                }
            }
            "max-age" => {
                if !cb(calls, "max_age", vec![&attribute_value])?.coerce_to_bool() {
                    continue;
                }
            }
            "samesite" => {
                let lowered = bytes(&attribute_value)?.to_ascii_lowercase();
                if !matches!(lowered.as_slice(), b"lax" | b"strict" | b"none") {
                    continue;
                }
                attribute_value = binary(lowered);
            }
            _ => {}
        }
        put(&mut data, &text(key)?, &attribute_value)?;
    }
    if let Some(age) = array(&data)?.get("max-age") {
        let age = builtin("intval", vec![age])?;
        let now = cb(calls, "time", vec![])?;
        let expires = field(&data, "expires")?;
        let age = age.dereference().long().unwrap_or(0);
        let new_expiry = if age > 0 {
            let limited = now.dereference().long().and_then(|now| {
                i64::MAX
                    .checked_sub(now)
                    .and_then(|room| now.checked_add(age.min(room)))
            });
            Some(match limited {
                Some(value) => value.into_zval(false)?,
                None => cb(calls, "limit", vec![&age, &now])?,
            })
        } else {
            let future = if let (Some(expires), Some(now)) =
                (expires.dereference().long(), now.dereference().long())
            {
                expires > now
            } else {
                cb(calls, "gt", vec![&expires, &now])?.coerce_to_bool()
            };
            if future {
                Some(copy(&now))
            } else if expires.dereference().long() == Some(0) {
                Some(1_i64.into_zval(false)?)
            } else {
                None
            }
        };
        if let Some(expiry) = new_expiry {
            put(&mut data, &text("expires")?, &expiry)?;
        }
    }
    cb(calls, "build", vec![&name, &value, &data])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_cookie_parse))
}
