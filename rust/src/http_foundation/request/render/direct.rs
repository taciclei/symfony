use super::super::prepare::string;
use super::cookies;
use crate::http_foundation::headers::render as fields;
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

#[unsafe(no_mangle)]
extern "C" fn symfony_render_builtins() -> bool {
    macro_rules! standard {
        ($name:literal) => {
            crate::values::builtin_function(
                concat!(r"symfony\component\httpfoundation\", $name),
                $name,
            )
        };
    }
    standard!("array_keys")
        && standard!("array_map")
        && standard!("strlen")
        && standard!("ksort")
        && standard!("max")
        && standard!("ucwords")
        && standard!("sprintf")
        && standard!("http_build_query")
        && standard!("implode")
        && standard!("str_replace")
        && standard!("rawurlencode")
}

#[unsafe(no_mangle)]
extern "C" fn symfony_render_fields(
    values: &ZendHashTable,
    cookie: bool,
    result: &mut MaybeUninit<Zval>,
) {
    let mut out = Vec::new();
    let rendered = if cookie {
        cookies::append(&mut out, values)
    } else {
        fields::append(&mut out, values)
    };
    if rendered.is_some() {
        result.write(string(&out));
    }
}

fn bytes(value: &Zval) -> Option<&[u8]> {
    Some(value.zend_str()?.as_bytes())
}

// No PHP callbacks and no cache writes. The first read still goes through
// getContent(), getMethod() and getRequestUri() in their original order.
#[unsafe(no_mangle)]
extern "C" fn symfony_render_request(
    method: &Zval,
    uri: &Zval,
    server: &ZendHashTable,
    headers: &ZendHashTable,
    cookies: &ZendHashTable,
    body: &Zval,
    result: &mut MaybeUninit<Zval>,
) {
    let (Some(verb), Some(target), Some(content)) = (bytes(method), bytes(uri), bytes(body)) else {
        return;
    };
    let protocol = match server.get("SERVER_PROTOCOL") {
        Some(value) if !value.is_null() => {
            let Some(text) = bytes(value) else { return };
            text
        }
        _ => b"",
    };
    if verb.len() + target.len() + protocol.len() + content.len() > 1024 * 1024 {
        return;
    }
    let mut out =
        Vec::with_capacity(verb.len() + target.len() + protocol.len() + content.len() + 128);
    out.extend_from_slice(verb);
    out.push(b' ');
    out.extend_from_slice(target);
    out.push(b' ');
    out.extend_from_slice(protocol);
    out.extend_from_slice(b"\r\n");
    if fields::append(&mut out, headers).is_none() || cookies::append(&mut out, cookies).is_none() {
        return;
    }
    out.extend_from_slice(b"\r\n");
    out.extend_from_slice(content);
    result.write(string(&out));
}
