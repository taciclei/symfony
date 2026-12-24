use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::cb;
use super::bytes;
use crate::registry::pending_exception;
use crate::values::CheckedCall;

#[php_function]
pub fn symfony_rust_http_redirect_initialize(
    response: &Zval,
    url: &Zval,
    code: i64,
    calls: &ZendHashTable,
) -> PhpResult {
    response.call_method("setTargetUrl", vec![url])?;
    pending_exception()?;
    if !response.call_method("isRedirect", vec![])?.coerce_to_bool() {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    if matches!(code, 301 | 308) && !cb(calls, "explicit", vec![])?.coerce_to_bool() {
        cb(calls, "headers", vec![])?.call_method("remove", vec![&"cache-control"])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_redirect_target(
    response: &Zval,
    url: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    if bytes(url)?.is_empty() {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    cb(calls, "write", vec![])?;
    pending_exception()?;
    let escaped = cb(calls, "escape", vec![])?;
    let escaped = bytes(&escaped)?;
    let segments: [&[u8]; 5] = [
        b"<!DOCTYPE html>\n<html>\n    <head>\n        <meta charset=\"UTF-8\" />\n        <meta http-equiv=\"refresh\" content=\"0;url='",
        b"'\" />\n\n        <title>Redirecting to ",
        b"</title>\n    </head>\n    <body>\n        Redirecting to <a href=\"",
        b"\">",
        b"</a>.\n    </body>\n</html>",
    ];
    let mut html = segments[0].to_vec();
    for segment in &segments[1..] {
        html.extend_from_slice(escaped);
        html.extend_from_slice(segment);
    }
    let mut content = Zval::null();
    content.set_binary(html);
    response.call_method("setContent", vec![&content])?;
    pending_exception()?;
    cb(calls, "headers", vec![])?.call_method("set", vec![&"Location", url])?;
    pending_exception()?;
    cb(calls, "headers", vec![])?
        .call_method("set", vec![&"Content-Type", &"text/html; charset=utf-8"])?;
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_redirect_initialize))
        .function(wrap_function!(symfony_rust_http_redirect_target))
}
