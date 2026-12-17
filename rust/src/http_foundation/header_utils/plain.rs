use super::super::pcre::Pcre;
use super::{binary, bytes, copy};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::Bucket;
use ext_php_rs::ffi::zend_fetch_function_str;
use ext_php_rs::flags::FunctionType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_pcre_defaults() -> bool;
    fn symfony_zend_packed_values(array: *const ZendHashTable) -> *const Zval;
    fn symfony_zend_dense_buckets(array: *const ZendHashTable) -> *const Bucket;
    fn symfony_zend_lower_key(result: *mut ZendHashTable, name: *const Zval, value: *const Zval);
}

fn defaults() -> bool {
    // SAFETY: Reads the active request's PCRE and observer settings only.
    unsafe { symfony_zend_pcre_defaults() }
}

fn builtin(local: &'static str, global: &'static str) -> bool {
    // SAFETY: Lowercase ASCII literals with their exact lengths. No function
    // pointer escapes this lookup or survives a call into userland.
    unsafe {
        zend_fetch_function_str(local.as_ptr().cast(), local.len()).is_null()
            && zend_fetch_function_str(global.as_ptr().cast(), global.len())
                .as_ref()
                .is_some_and(|f| matches!(f.function_type(), Ok(FunctionType::Internal)))
    }
}

macro_rules! standard {
    ($name:literal) => {
        builtin(concat!(r"symfony\component\httpfoundation\", $name), $name)
    };
}

fn packed(array: &ZendHashTable) -> Option<&[Zval]> {
    if array.nNumUsed == 0 {
        return Some(&[]);
    }
    // SAFETY: The bridge rejects holes and mixed layouts. The borrowed
    // argument roots all elements. No callbacks run during traversal.
    let values = unsafe { symfony_zend_packed_values(array) };
    if values.is_null() {
        return None;
    }
    // SAFETY: The nonempty table has nNumUsed contiguous, initialized zvals.
    Some(unsafe { std::slice::from_raw_parts(values, array.nNumUsed as usize) })
}

fn insert(result: &mut ZendHashTable, name: &Zval, value: &Zval) {
    debug_assert!(name.is_string());
    // SAFETY: String key and scalar value remain live while Zend copies
    // them into a new, unaliased table, including numeric key conversion.
    unsafe { symfony_zend_lower_key(result, name, value) };
}

#[php_function]
#[php(sensitive(parts))]
pub fn symfony_rust_header_utils_map(parts: &ZendHashTable) -> PhpResult<Zval> {
    if !standard!("strtolower") {
        return Ok(Zval::null());
    }
    let Some(rows) = packed(parts) else {
        return Ok(Zval::null());
    };
    let mut result = ZendHashTable::with_capacity(rows.len() as u32);
    let flag = true.into_zval(false)?;
    for part in rows {
        let Some([name, rest @ ..]) = part.array().and_then(packed) else {
            return Ok(Zval::null());
        };
        if !name.is_string() {
            return Ok(Zval::null());
        }
        let value = match rest.first() {
            None => &flag,
            Some(v) if v.is_null() => &flag,
            Some(v) if v.is_string() || v.is_true() || v.is_false() => v,
            _ => return Ok(Zval::null()),
        };
        insert(&mut result, name, value);
    }
    let mut output = Zval::null();
    output.set_hashtable(result);
    Ok(output)
}

fn string(raw: &[u8]) -> Zval {
    let mut value = Zval::null();
    value.set_zend_string(ZendStr::new(raw, false));
    value
}

// HeaderUtils::quote uses a narrower alphabet than RFC 9213 targets.
// In particular, a plus sign in a directive value requires quotes.
fn token(raw: &[u8]) -> bool {
    !raw.is_empty()
        && raw.iter().all(|c| {
            c.is_ascii_alphanumeric()
                || matches!(
                    c,
                    b'!' | b'#'
                        | b'$'
                        | b'%'
                        | b'&'
                        | b'\''
                        | b'*'
                        | b'-'
                        | b'.'
                        | b'^'
                        | b'_'
                        | b'`'
                        | b'|'
                        | b'~'
                )
        })
}

#[php_function]
#[php(sensitive(assoc, separator))]
pub fn symfony_rust_header_utils_join(assoc: &ZendHashTable, separator: &Zval) -> PhpResult<Zval> {
    if !defaults() || !standard!("preg_match") || !standard!("addcslashes") || assoc.nNumUsed == 0 {
        return Ok(Zval::null());
    }
    // SAFETY: The input array remains rooted and unmodified. No PHP calls
    // occur until the complete output has been built or the scan abandoned.
    let start = unsafe { symfony_zend_dense_buckets(assoc) };
    if start.is_null() {
        return Ok(Zval::null());
    }
    // SAFETY: The bridge excludes packed arrays and holes, and nNumUsed is nonzero.
    let entries = unsafe { std::slice::from_raw_parts(start, assoc.nNumUsed as usize) };
    let mut output = Vec::with_capacity(96);
    let sep = bytes(separator)?;
    for (i, entry) in entries.iter().enumerate() {
        // SAFETY: A non-null key is a Zend string owned by the borrowed array.
        let Some(name) = (unsafe { entry.key.as_ref() }) else {
            return Ok(Zval::null());
        };
        if i != 0 {
            output.extend_from_slice(sep);
            output.push(b' ');
        }
        output.extend_from_slice(name.as_bytes());
        let item = &entry.val;
        if item.is_true() {
            continue;
        }
        if !item.is_string() {
            return Ok(Zval::null());
        }
        let raw = bytes(item)?;
        // PHP's /i depends on LC_CTYPE, and $ also accepts a final newline.
        if raw.len() > 8192 || !raw.is_ascii() || raw.ends_with(b"\n") {
            return Ok(Zval::null());
        }
        output.push(b'=');
        if token(raw) {
            output.extend_from_slice(raw);
        } else {
            output.push(b'"');
            for &b in raw {
                if matches!(b, b'"' | b'\\') {
                    output.push(b'\\');
                }
                output.push(b);
            }
            output.push(b'"');
        }
    }
    Ok(binary(output))
}

// Only handle unambiguous fields here. Mixed quoted and bare segments,
// escapes, control bytes and repeated equals keep Symfony's PCRE scanner.
#[php_function]
#[php(sensitive(header))]
pub fn symfony_rust_header_utils_directives(header: &Zval, combine: bool) -> PhpResult<Zval> {
    let Some(header) = header.zend_str() else {
        return Ok(Zval::null());
    };
    let raw = header.as_bytes();
    if raw.len() > 8192
        || !defaults()
        || !standard!("preg_match_all")
        || !standard!("preg_quote")
        || !standard!("preg_replace")
        || !standard!("trim")
        || !standard!("substr")
        || combine && !standard!("strtolower")
        || raw.iter().any(|b| !matches!(b, b' '..=b'~') || *b == b'\\')
    {
        return Ok(Zval::null());
    }
    let mut result = ZendHashTable::with_capacity(4);
    let flag = true.into_zval(false)?;
    let mut rest = raw;
    while !rest.is_empty() {
        let n = rest
            .iter()
            .position(|c| matches!(c, b',' | b'=' | b'"'))
            .unwrap_or(rest.len());
        let name = rest[..n].trim_ascii();
        rest = &rest[n..];
        if rest.first() == Some(&b'"') {
            return Ok(Zval::null());
        }
        let value = if let Some(after) = rest.strip_prefix(b"=") {
            let after = after.trim_ascii_start();
            if let Some(quoted) = after.strip_prefix(b"\"") {
                let Some(end) = quoted.iter().position(|c| *c == b'"') else {
                    return Ok(Zval::null());
                };
                rest = quoted[end + 1..].trim_ascii_start();
                if !rest.is_empty() && !rest.starts_with(b",") {
                    return Ok(Zval::null());
                }
                Some(&quoted[..end])
            } else {
                let n = after
                    .iter()
                    .position(|c| matches!(c, b',' | b'=' | b'"'))
                    .unwrap_or(after.len());
                rest = &after[n..];
                if !rest.is_empty() && !rest.starts_with(b",") {
                    return Ok(Zval::null());
                }
                Some(after[..n].trim_ascii_end())
            }
        } else {
            None
        };
        rest = rest.strip_prefix(b",").unwrap_or(rest);
        if name.is_empty() && value.is_none() {
            continue;
        }
        let name = string(name);
        let value = value.map(string);
        if combine {
            insert(&mut result, &name, value.as_ref().unwrap_or(&flag));
        } else {
            let eq = value.is_some();
            emit(&mut result, Some(name), value, eq)?;
        }
    }
    let mut out = Zval::null();
    out.set_hashtable(result);
    Ok(out)
}

#[php_function]
#[php(sensitive(matches))]
pub fn symfony_rust_header_utils_pairs(matches: &ZendHashTable) -> PhpResult<Zval> {
    if !defaults()
        || !standard!("substr")
        || !standard!("preg_match_all")
        || !standard!("preg_replace")
        || !standard!("preg_quote")
        || !standard!("trim")
    {
        return Ok(Zval::null());
    }
    let Some(replacer) = Pcre::replacer() else {
        return Ok(Zval::null());
    };
    let pattern = binary(br#"/\\(.)|"/"#.to_vec());
    let replacement = binary(b"$1".to_vec());
    let mut result = ZendHashTable::with_capacity(4);
    let mut name: Option<Vec<u8>> = None;
    let mut value: Option<Vec<u8>> = None;
    let mut eq = false;
    for (_, row) in matches.iter() {
        let Some(captures) = row.array() else {
            return Ok(Zval::null());
        };
        let separator = captures.get_index(1);
        if let Some(mark) = separator {
            if bytes(mark)? == b"," {
                emit(
                    &mut result,
                    name.take().map(binary),
                    value.take().map(binary),
                    eq,
                )?;
                eq = false;
                continue;
            }
            if !eq {
                eq = true;
                continue;
            }
        }
        let Some(subject) = captures.get_index(0).filter(|s| s.is_string()) else {
            return Ok(Zval::null());
        };
        let slot = if eq { &mut value } else { &mut name };
        let buffer = slot.get_or_insert_with(Vec::new);
        let raw = bytes(subject)?;
        if !raw.iter().any(|c| matches!(c, b'\\' | b'"')) {
            buffer.extend_from_slice(raw);
            continue;
        }
        let decoded = replacer.call([copy(&pattern), copy(&replacement), copy(subject)])?;
        if !decoded.is_string() {
            return Ok(Zval::null());
        }
        buffer.extend_from_slice(bytes(&decoded)?);
    }
    emit(&mut result, name.map(binary), value.map(binary), eq)?;
    let mut out = Zval::null();
    out.set_hashtable(result);
    Ok(out)
}

fn emit(
    output: &mut ZendHashTable,
    name: Option<Zval>,
    value: Option<Zval>,
    eq: bool,
) -> PhpResult<()> {
    if name.is_none() && !eq {
        return Ok(());
    }
    let mut parts = ZendHashTable::with_capacity(2);
    parts.push(name.unwrap_or_else(|| binary(vec![])))?;
    if eq {
        parts.push(value.unwrap_or_else(|| binary(vec![])))?;
    }
    let mut list = Zval::null();
    list.set_hashtable(parts);
    output.push(list)?;
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_header_utils_directives))
        .function(wrap_function!(symfony_rust_header_utils_pairs))
        .function(wrap_function!(symfony_rust_header_utils_map))
        .function(wrap_function!(symfony_rust_header_utils_join))
}
