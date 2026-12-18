use super::super::headers::{builtin, cb};
use super::{RESERVED, binary, bytes};
use crate::values::CheckedCall;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn append(output: &mut Vec<u8>, value: &Zval) -> PhpResult {
    if !value.dereference().is_null() {
        output.extend_from_slice(bytes(value)?);
    }
    Ok(())
}

pub(super) fn append_name(output: &mut Vec<u8>, name: &[u8], raw: bool) {
    let replacements: [&[u8]; 9] = [
        b"%3D", b"%2C", b"%3B", b"%20", b"%09", b"%0D", b"%0A", b"%0B", b"%0C",
    ];
    for byte in name {
        if !raw && let Some(index) = RESERVED.iter().position(|reserved| reserved == byte) {
            output.extend_from_slice(replacements[index]);
        } else {
            output.push(*byte);
        }
    }
    output.push(b'=');
}

#[php_function]
pub fn symfony_rust_cookie_render(cookie: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    let raw = cookie.call_method("isRaw", vec![])?.coerce_to_bool();
    let name = cookie.call_method("getName", vec![])?;
    let mut output = Vec::new();
    append_name(&mut output, bytes(&name)?, raw);
    let value = cookie.call_method("getValue", vec![])?;
    if value.dereference().is_null() || bytes(&value)?.is_empty() {
        output.extend_from_slice(b"deleted; expires=");
        append(&mut output, &cb(calls, "deleted", vec![])?)?;
        output.extend_from_slice(b"; Max-Age=0");
    } else {
        let value = if cookie.call_method("isRaw", vec![])?.coerce_to_bool() {
            cookie.call_method("getValue", vec![])?
        } else {
            cb(calls, "value", vec![])?
        };
        append(&mut output, &value)?;
        if cookie
            .call_method("getExpiresTime", vec![])?
            .dereference()
            .long()
            != Some(0)
        {
            output.extend_from_slice(b"; expires=");
            append(&mut output, &cb(calls, "date", vec![])?)?;
            output.extend_from_slice(b"; Max-Age=");
            append(
                &mut output,
                &builtin("strval", vec![&cookie.call_method("getMaxAge", vec![])?])?,
            )?;
        }
    }
    for (method, prefix) in [
        ("getPath", b"; path=".as_slice()),
        ("getDomain", b"; domain="),
    ] {
        if cookie.call_method(method, vec![])?.coerce_to_bool() {
            output.extend_from_slice(prefix);
            append(&mut output, &cookie.call_method(method, vec![])?)?;
        }
    }
    for (method, suffix) in [
        ("isSecure", b"; secure".as_slice()),
        ("isHttpOnly", b"; httponly"),
    ] {
        if cookie.call_method(method, vec![])?.coerce_to_bool() {
            output.extend_from_slice(suffix);
        }
    }
    if !cookie
        .call_method("getSameSite", vec![])?
        .dereference()
        .is_null()
    {
        output.extend_from_slice(b"; samesite=");
        append(&mut output, &cookie.call_method("getSameSite", vec![])?)?;
    }
    if cookie
        .call_method("isPartitioned", vec![])?
        .coerce_to_bool()
    {
        output.extend_from_slice(b"; partitioned");
    }
    Ok(binary(output))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_cookie_render))
}
