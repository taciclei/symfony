use super::{bytes, normalize};
use crate::registry::copy;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;

// RFC 9213 uses the complete HTTP token alphabet. HeaderUtils::quote()
// has a narrower set of unquoted values that excludes the plus sign.
const TOKEN: [bool; 256] = {
    let mut table = [false; 256];
    let mut i = 0;
    while i < table.len() {
        let c = i as u8;
        table[i] = c.is_ascii_alphanumeric()
            || matches!(c, b'!' | b'#'..=b'\'' | b'*' | b'+' | b'-' | b'.' | b'^'..=b'`' | b'|' | b'~');
        i += 1;
    }
    table
};

fn cache_target(bytes: &[u8]) -> bool {
    !bytes.is_empty() && bytes.len() <= 8192 && bytes.iter().all(|&b| TOKEN[usize::from(b)])
}

#[unsafe(no_mangle)]
extern "C" fn symfony_cache_target(target: &Zval) -> bool {
    target
        .zend_str()
        .is_some_and(|s| cache_target(s.as_bytes()))
}

// 0 keeps the scoped path: Set-Cookie clears the cookies, Date is written
// again and numeric names use integer keys. 2 also clears the directives.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_header_drop(name: *const u8, length: usize, response: bool) -> i32 {
    // SAFETY: The bridge passes its normalized copy of the live field name.
    match unsafe { std::slice::from_raw_parts(name, length) } {
        b"set-cookie" | b"date" if response => 0,
        b"cache-control" => 2,
        [first, ..] if first.is_ascii_lowercase() => 1,
        _ => 0,
    }
}

#[php_function]
#[php(sensitive(name))]
pub fn symfony_rust_response_field(name: &Zval, write: bool) -> PhpResult<Zval> {
    let normalized = normalize(name)?;
    let field = bytes(&normalized)?;
    if field == b"set-cookie"
        || write
            && matches!(
                field,
                b"cache-control" | b"etag" | b"last-modified" | b"expires"
            )
    {
        return Ok(Zval::null());
    }
    Ok(normalized)
}

#[php_function]
#[php(sensitive(directives, name, value))]
pub fn symfony_rust_targeted_update(
    directives: &Zval,
    name: &Zval,
    value: &Zval,
) -> PhpResult<Zval> {
    let mut updated = copy(directives);
    let mut index = Zval::null();
    let mut name = copy(name);
    // SAFETY: Owned zvals hold the key and result throughout conversion.
    unsafe { super::symfony_zend_array_key(&mut name, &mut index) };
    crate::registry::pending_exception()?;
    if value.is_false() {
        crate::registry::remove(&mut updated, &index)?;
    } else {
        crate::values::assign_key(&mut updated, &index, value)?;
    }
    Ok(updated)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_response_field))
        .function(wrap_function!(symfony_rust_targeted_update))
}

#[cfg(test)]
mod tests {
    use super::cache_target;

    #[test]
    fn bounded_http_tokens() {
        let alphabet =
            b"0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz!#$%&'*+-.^_`|~";
        for byte in u8::MIN..=u8::MAX {
            assert_eq!(
                alphabet.contains(&byte),
                cache_target(&[b'A', byte, b'0']),
                "{byte}"
            );
        }
        assert!(!cache_target(b""));
        assert!(cache_target(&[b'x'; 8192]));
        assert!(!cache_target(&[b'x'; 8193]));
    }
}
