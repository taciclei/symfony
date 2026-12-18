use super::render::append_name;
use crate::http_foundation::request::path::query::encode;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::mem::MaybeUninit;

unsafe extern "C" {
    fn symfony_zend_cookie_fields(cookie: &Zval, fields: *mut *const Zval) -> bool;
}

// Restrict direct reads to nonempty session cookies. All other cookies need
// live time(), gmdate(), expiry arithmetic or virtual getters in PHP order.
fn line(cookie: &Zval) -> Option<Vec<u8>> {
    let mut fields = [std::ptr::null(); 11];
    // SAFETY: The bridge fills eleven pointers only for the exact non-lazy
    // Cookie layout. The argument keeps its properties alive without callbacks.
    if !unsafe { symfony_zend_cookie_fields(cookie, fields.as_mut_ptr()) } {
        return None;
    }
    // SAFETY: Every slot was initialized above. References remain scoped
    // to this call and no borrowed values are written through.
    let [
        name,
        value,
        expires,
        path,
        domain,
        secure,
        default,
        http,
        raw,
        same_site,
        partitioned,
    ] = fields.map(|slot| unsafe { &*slot });
    let name = name.zend_str()?.as_bytes();
    let value = value.zend_str()?.as_bytes();
    if value.is_empty() || expires.long()? != 0 || name.len() + value.len() > 16384 {
        return None;
    }
    let raw = raw.bool()?;
    let mut out = Vec::with_capacity(name.len() + value.len() + 100);
    append_name(&mut out, name, raw);
    if raw {
        out.extend_from_slice(value);
    } else {
        encode(&mut out, value);
    }
    for (field, prefix) in [(path, b"; path=".as_slice()), (domain, b"; domain=")] {
        if field.is_null() {
            continue;
        }
        let bytes = field.zend_str()?.as_bytes();
        if bytes.len() > 4096 {
            return None;
        }
        if !matches!(bytes, b"" | b"0") {
            out.extend_from_slice(prefix);
            out.extend_from_slice(bytes);
        }
    }
    if if secure.is_null() {
        default.bool()?
    } else {
        secure.bool()?
    } {
        out.extend_from_slice(b"; secure");
    }
    if http.bool()? {
        out.extend_from_slice(b"; httponly");
    }
    if !same_site.is_null() {
        let bytes = same_site.zend_str()?.as_bytes();
        if bytes.len() > 128 {
            return None;
        }
        out.extend_from_slice(b"; samesite=");
        out.extend_from_slice(bytes);
    }
    if partitioned.bool()? {
        out.extend_from_slice(b"; partitioned");
    }
    Some(out)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_render_cookie(cookie: &Zval, result: &mut MaybeUninit<Zval>) {
    if let Some(line) = line(cookie) {
        let mut value = Zval::null();
        value.set_zend_string(ZendStr::new(&line, false));
        result.write(value);
    }
}

pub(in crate::http_foundation) fn rows(cookies: &ZendHashTable) -> Option<Vec<Vec<u8>>> {
    let mut rows = Vec::new();
    let mut budget = 256_usize;
    let mut bytes = 1024 * 1024_usize;
    for (_, paths) in cookies.iter() {
        budget = budget.checked_sub(1)?;
        for (_, group) in paths.array()?.iter() {
            budget = budget.checked_sub(1)?;
            for (_, cookie) in group.array()?.iter() {
                budget = budget.checked_sub(1)?;
                let row = line(cookie)?;
                bytes = bytes.checked_sub(row.len())?;
                rows.push(row);
            }
        }
    }
    Some(rows)
}
